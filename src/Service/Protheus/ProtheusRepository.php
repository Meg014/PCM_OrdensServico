<?php
declare(strict_types=1);

namespace App\Service\Protheus;

use App\Database\Driver\ProtheusReadOnly;
use App\Model\Table\WorkOrderSnapshotsTable;
use App\Service\PcmServiceClassifier;
use App\Service\StreamingXlsxReport;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

final class ProtheusRepository implements ProtheusReaderInterface
{
    private Connection $connection;

    private ?array $historyUserColumns = null;
    private ?string $effectiveAreas = null;

    private ?string $historicalOffseasonServices = null;

    private ?float $deadline;

    private string $sectorStage = 'connection';
    private ?string $equipmentSubstring = null;
    private ?array $sectorPeriod = null;
    private bool $sortByCreation = false;
    private ?array $plannedPeriod = null;
    private array $auditSelection = [];
    private string $drilldownNumber = '';

    public function withAuditSelection(array $query): self
    {
        $copy = clone $this;
        $copy->auditSelection = OrderAuditSelection::normalize($query);
        $copy->drilldownNumber = !empty($query['card']) || !empty($query['backlog_age']) ? trim($query['os'] ?? '') : '';
        return $copy;
    }

    public function initialUsers(): array
    {
        return $this->read(OrderAuditQueries::USERS);
    }

    public function openOrdersForComparison(): array
    {
        return PossibleDuplicateOrders::withoutRoutes($this->read(ProtheusQueries::OPEN_FOR_COMPARISON));
    }

    /** Two bounded reads per batch; STQ originals and summary provenance stay separate. */
    public function summarizeOrders(array $orders): array
    {
        if ($orders === []) return [];
        $identities = []; $selected = [];
        foreach ($orders as $row) {
            $key = json_encode([(string)$row['TJ_FILIAL'], (string)$row['TJ_ORDEM']], JSON_THROW_ON_ERROR);
            $identities[$key] = ['branch' => (string)$row['TJ_FILIAL'], 'number' => (string)$row['TJ_ORDEM']];
            $selected[$key] = $row;
        }
        foreach ($this->read(OrderAuditQueries::BATCH, ['identities' => json_encode(array_values($identities), JSON_THROW_ON_ERROR)]) as $row) {
            $key = json_encode([(string)$row['TJ_FILIAL'], (string)$row['TJ_ORDEM']], JSON_THROW_ON_ERROR);
            if (isset($selected[$key])) $selected[$key] = array_replace($selected[$key], $row);
        }
        $executions = \App\Service\ActionPlanExecution::attach(array_values($identities), $this->actionPlanExecution(array_values($identities)));
        foreach ($executions as $execution) {
            $key = json_encode([$execution['branch'], $execution['number']], JSON_THROW_ON_ERROR);
            $selected[$key]['executed_service_original'] = $execution['executed_service'];
            $selected[$key]['execution_summary'] = ExecutedServicePresentation::resolve($execution['executed_service'],
                $selected[$key] + ['original_description' => $selected[$key]['descricao'] ?? null]);
            if (isset($selected[$key]['status'])) $selected[$key]['status'] = $selected[$key]['execution_summary']['status'];
        }
        foreach ($orders as &$row) {
            $key = json_encode([(string)$row['TJ_FILIAL'], (string)$row['TJ_ORDEM']], JSON_THROW_ON_ERROR);
            $row = array_replace($row, $selected[$key]);
        }
        unset($row);
        return $orders;
    }
    private ?string $checklistService = null;

    public function withChecklistFilter(array $filters): self
    {
        $filters = ChecklistServiceFilter::normalize($filters);
        $copy = clone $this;
        $copy->checklistService = $filters['service_scope'] === 'checklist' ? $filters['checklist_service'] : null;

        return $copy;
    }

    public function checklistServices(): array
    {
        return $this->read(ChecklistServiceFilter::options());
    }

    public function withCreationDateOrder(): self
    {
        $copy = clone $this;
        $copy->sortByCreation = true;

        return $copy;
    }

    public function withPlannedPeriod(array $filters): self
    {
        $copy = clone $this;
        $copy->plannedPeriod = \App\Service\PcmPeriod::fromFilters($filters);

        return $copy;
    }

    /** An isolated listing/export scope; existing dashboard repository instances stay unchanged. */
    public function withEquipmentSubstring(string $term): self
    {
        if (strlen($term) > 100) throw new InvalidArgumentException('Pesquisa inválida.');
        $copy = clone $this;
        $copy->equipmentSubstring = OrderListingService::equipmentNamePattern($term);

        return $copy;
    }

    /** Technical stage only; used by the explicit CLI diagnostic, never web payloads. */
    public function sectorDiagnosticStage(): string
    {
        return $this->sectorStage;
    }

    public function __construct(?Connection $connection = null, ?int $budgetSeconds = null, private readonly ?string $areaScope = null,
        private readonly ?\App\Service\OrderReclassificationService $reclassifications = null)
    {
        if ($areaScope !== null && !preg_match('/^[A-Z0-9_-]{1,30}$/D', $areaScope)) {
            throw new InvalidArgumentException('Escopo de área inválido.');
        }
        $connection ??= ConnectionManager::get('protheus');
        if (!$connection instanceof Connection || !$connection->getDriver() instanceof ProtheusReadOnly) {
            throw new RuntimeException('O datasource protheus exige o driver ProtheusReadOnly.');
        }
        $this->connection = $connection;
        $this->deadline = $budgetSeconds === null ? null : microtime(true) + max(1, $budgetSeconds);
        if ($budgetSeconds !== null) {
            $connection->getDriver()->limitQueryTime(min(5, max(1, $budgetSeconds)));
        }
    }

    public function health(): bool
    {
        return (int)$this->read(ProtheusQueries::HEALTH)[0]['connection_ok'] === 1;
    }

    public function reconciliation(array $filters, string $asOf): array
    {
        $params = array_fill_keys(['filial', 'area', 'bem', 'servico', 'centro', 'tipo', 'situacao', 'termino', 'unidade'], '');
        $params = array_replace($params, array_intersect_key($filters, $params));
        $params['cutoff'] = str_replace('-', '', WorkOrderSnapshotsTable::OPERATIONAL_START);
        $period = \App\Service\PcmPeriod::fromFilters($filters);
        if ($period !== null) $params += ['dashboard_start' => $period['date_start'], 'dashboard_end' => $period['date_end']];

        $result = ['totals' => $this->read(PcmReconciliationQueries::totals($period !== null, ($filters['period_mode'] ?? '') === 'default_completed'), $params),
            'quality' => $this->read(PcmReconciliationQueries::QUALITY, ['as_of' => $asOf])];
        if ($period !== null) {
            $issuedParams = array_diff_key($params, array_flip(['cutoff', 'dashboard_start', 'dashboard_end']));
            $issuedParams += ['centro_modo' => '', 'date_start' => $period['date_start'],
                'date_end' => $period['date_end'], 'nome_bem' => '', 'analitico' => ''];
            $branch = $params['filial'] !== '';
            $equipment = $params['bem'] !== '';
            if (!$branch) unset($issuedParams['filial']);
            if (!$equipment) unset($issuedParams['bem']);
            $issued = $this->read(ProtheusQueries::orders(false, $branch, $equipment, true, false, false, true), $issuedParams);
            $result['issued_count'] = (int)$issued[0]['total'];
        }

        return $result;
    }

    public function completionFields(): array
    {
        return $this->read(PcmReconciliationQueries::COMPLETION_FIELDS);
    }

    public function closedStatusTotals(): array
    {
        return $this->read(PcmReconciliationQueries::CLOSED_BY_AREA);
    }

    public function missingCompletionAudit(): array
    {
        $orders = $this->read(MissingCompletionAuditQueries::ORDERS);
        $identities = array_map(static fn(array $row): array => ['branch' => $row['TJ_FILIAL'], 'number' => $row['TJ_ORDEM']], $orders);

        return ['orders' => $orders, 'execution' => $this->actionPlanExecution($identities),
            'columns' => $this->read(MissingCompletionAuditQueries::COLUMNS),
            'comparison' => $this->read(MissingCompletionAuditQueries::COMPARISON),
            'history_metadata' => $this->read(ActionPlanObservationQueries::HISTORY_METADATA)];
    }

    public function actionPlan(string $start, string $end, string $unit = ProtheusUnit::ALL): array
    {
        return $this->read(ActionPlanQuery::sql(), [
            'date_start' => $start, 'date_end' => $end, 'unidade' => ProtheusUnit::validate($unit),
        ]);
    }

    public function actionPlanExecution(array $orders): array
    {
        if ($orders === []) return [];
        $identities = [];
        foreach ($orders as $order) {
            $identity = ['branch' => (string)$order['branch'], 'number' => (string)$order['number']];
            $identities[json_encode($identity, JSON_THROW_ON_ERROR)] = $identity;
        }
        return $this->read(ActionPlanExecutionQuery::SQL, [
            'identities' => json_encode(array_values($identities), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function findAreas(): array
    {
        return $this->read(ProtheusQueries::AREAS);
    }

    public function reclassificationPreview(string $branch, array $numbers): array
    {
        return $this->read(ReclassificationQueries::PREVIEW, ['branch' => $branch, 'numbers' => json_encode($numbers, JSON_THROW_ON_ERROR)]);
    }

    public function suggestEquipment(string $term): array
    {
        if (mb_strlen($term) < 2 || strlen($term) > 100 || preg_match('/[\x00-\x1F\x7F]/', $term)) {
            throw new InvalidArgumentException('Digite entre 2 e 100 caracteres.');
        }
        $pattern = OrderListingService::equipmentNamePattern($term);

        return $this->read(EquipmentLookupQueries::SEARCH, ['term' => $pattern, 'name_term' => $pattern]);
    }

    /** One additional read per visible/exported batch, never one read per O.S. */
    public function describeOrders(array $orders): array
    {
        if ($orders === []) return [];
        if (count($orders) > StreamingXlsxReport::BATCH_SIZE) throw new InvalidArgumentException('Lote de descrições excedido.');
        $keys = [];
        foreach ($orders as $order) {
            $key = json_encode([(string)$order['TJ_FILIAL'], (string)$order['TJ_ORDEM']], JSON_THROW_ON_ERROR);
            $keys[$key] = ['branch' => (string)$order['TJ_FILIAL'], 'number' => (string)$order['TJ_ORDEM']];
        }
        $sources = [];
        foreach ($this->read(OrderDescriptionQueries::BATCH, ['identities' => json_encode(array_values($keys), JSON_THROW_ON_ERROR)]) as $row) {
            $key = json_encode([(string)$row['TJ_FILIAL'], (string)$row['TJ_ORDEM']], JSON_THROW_ON_ERROR);
            $sources[$key] = $row['order_description'] ?? null;
        }
        foreach ($orders as &$order) {
            $key = json_encode([(string)$order['TJ_FILIAL'], (string)$order['TJ_ORDEM']], JSON_THROW_ON_ERROR);
            $order['original_description'] = array_key_exists($key, $sources) ? $sources[$key] : ($order['descricao'] ?? null);
            $order['descricao'] = OrderDescriptions::text($order['original_description']);
        }
        unset($order);

        return $orders;
    }

    /** Returns distinct cost-center codes for the established open opportunity-stop universe. */
    public function opportunityCostCenters(string $area, array $services): array
    {
        if (($area !== '' && preg_match('/^[A-Z0-9_-]{1,30}$/D', $area) !== 1) || count($services) !== 2) {
            throw new InvalidArgumentException('Oficina ou serviços inválidos.');
        }

        $params = ['service1' => $services[0], 'service2' => $services[1]];
        if ($area !== '') {
            $params['area'] = $area;
        }

        return $this->read(ProtheusSectorQueries::opportunityCostCenters($area !== ''), $params);
    }

    /** Fixed number of reads per equipment; no OS/resource hydration. */
    public function equipmentPortfolio(string $code, string $branch, array $filters, array $windows, int $page, int $limit, bool $export = false, string $sector = ''): array
    {
        if ($code === '' || strlen($code) > 100 || strlen($branch) > 100 || $page < 1 || $limit < 1 || $page > intdiv(PHP_INT_MAX, $limit) || $limit > ($export ? StreamingXlsxReport::BATCH_SIZE : 100)) {
            throw new InvalidArgumentException('Equipamento ou paginação inválidos.');
        }
        $header = $this->master(ProtheusEquipmentQueries::HEADER, $code, $branch);
        $sectorScoped = $sector !== '';
        $params = ['bem' => $code, 'filial' => $branch] + $filters;
        if ($sectorScoped) {
            $params['setor'] = $sector;
        }
        $summary = $this->read(ProtheusEquipmentQueries::summary($sectorScoped), $params + $windows);
        if (count($summary) !== 1 || (int)$summary[0]['identity_count'] > 1) {
            throw new RuntimeException('Histórico incompleto ou identidade ambígua.');
        }
        $rows = $this->read(ProtheusQueries::equipmentPortfolioPage($sectorScoped), $params + [
            'offset' => ($page - 1) * $limit, 'fetch' => $limit + 1,
        ], ['offset' => 'integer', 'fetch' => 'integer']);
        foreach ($rows as $row) {
            if ((int)$row['identity_count'] > 1 || (int)$row['equipment_matches'] > 1 || (int)$row['service_matches'] > 1) {
                throw new RuntimeException('Histórico ambíguo.');
            }
        }

        return ['header' => $header, 'summary' => $summary[0], 'orders' => array_slice($rows, 0, $limit),
            'has_more' => count($rows) > $limit];
    }

    /** Two aggregate reads and one bounded page, never hydration of resources or snapshots. */
    public function sector(array $params, int $page, int $limit, string $start, string $end, array $selection = [], bool $export = false): array
    {
        $this->sectorPeriod = [$start, $end];
        try {
            return $this->sectorScoped($params, $page, $limit, $start, $end, $selection, $export);
        } finally {
            $this->sectorPeriod = null;
        }
    }

    private function sectorScoped(array $params, int $page, int $limit, string $start, string $end, array $selection, bool $export): array
    {
        if ($page < 1 || $limit < 1 || $page > intdiv(PHP_INT_MAX, $limit) || $limit > ($export ? StreamingXlsxReport::BATCH_SIZE : 100)) {
            throw new InvalidArgumentException('Paginação inválida.');
        }
        $areaScoped = isset($params['area']) && $params['area'] !== '';
        // The first aggregate is the only sector read allowed to include Entressafra:
        // it resolves the exact centralized classifier population for the comparison cards.
        $this->sectorStage = 'SQL: ProtheusSectorQueries::aggregates() / comparison';
        $comparisonAggregate = $this->read(ProtheusSectorQueries::aggregates($areaScoped), $params + [
            'include_offseason' => '1', 'offseason_services' => '[]',
        ]);
        $classifier = new PcmServiceClassifier();
        $offseasonServices = [];
        $comparisonGroups = 0;
        foreach ($comparisonAggregate as $row) {
            if (($row['dimension'] ?? '') !== 'cards') continue;
            if (++$comparisonGroups > 2000 || $row['service_name'] === null) {
                throw new RuntimeException('ClassificaÃ§Ã£o incompleta.');
            }
            if ($classifier->classify($row['TJ_SERVICO'], $row['service_name'], $row['TJ_FILIAL']) === 'ENTRESSAFRA') {
                $pair = ['code' => $row['TJ_SERVICO'], 'name' => $row['service_name']];
                $offseasonServices[json_encode($pair, JSON_THROW_ON_ERROR)] = $pair;
            }
        }
        $params += ['include_offseason' => '',
            'offseason_services' => json_encode(array_values($offseasonServices), JSON_THROW_ON_ERROR)];
        $this->sectorStage = 'SQL: ProtheusSectorQueries::aggregates() / safra';
        $aggregate = $this->read(ProtheusSectorQueries::aggregates($areaScoped), $params);
        $this->sectorStage = 'SQL: ProtheusSectorQueries::equipmentRanking()';
        $allValidParams = $params;
        unset($allValidParams['cutoff']);
        $equipmentRanking = $this->read(ProtheusSectorQueries::equipmentRanking($areaScoped), $allValidParams);
        $this->sectorStage = 'SQL: ProtheusSectorQueries::historicalRankings()';
        $historicalRankings = $this->read(ProtheusSectorQueries::historicalRankings($areaScoped), $allValidParams);
        $backlogParams = $params;
        unset($backlogParams['cutoff']);
        $backlogParams['as_of'] = $selection['as_of'] ?? (new DateTimeImmutable())->format('Y-m-d');
        $this->sectorStage = 'SQL: ProtheusSectorQueries::backlog()';
        $backlogRows = $this->read(ProtheusSectorQueries::backlog($areaScoped), $backlogParams);
        $backlogAge = $selection['backlog_age'] ?? '';
        $pageParams = $backlogAge === '' ? $params : $backlogParams + ['backlog_age' => $backlogAge, 'backlog_bucket' => $backlogAge];
        $season = $selection['season'] ?? '';
        if ($season === 'offseason') $pageParams['include_offseason'] = '1';
        $seasonServices = [];
        if ($season !== '') {
            $this->sectorStage = 'validation: aggregates / season';
            $groupCount = 0;
            foreach ($comparisonAggregate as $row) {
                if (($row['dimension'] ?? '') !== 'cards') {
                    continue;
                }
                if (++$groupCount > 2000 || $row['service_name'] === null) {
                    throw new RuntimeException('Classificação incompleta.');
                }
                $resolved = $classifier->classify($row['TJ_SERVICO'], $row['service_name'], $row['TJ_FILIAL']) === 'ENTRESSAFRA' ? 'offseason' : 'safra';
                if ($resolved === $season) {
                    $pair = ['branch' => $row['TJ_FILIAL'], 'code' => $row['TJ_SERVICO'],
                        'name' => $row['service_name']];
                    $seasonServices[json_encode($pair, JSON_THROW_ON_ERROR)] = $pair;
                }
            }
        }
        $this->sectorStage = $backlogAge === '' ? 'SQL: ProtheusSectorQueries::page(false)' : 'SQL: ProtheusSectorQueries::page(true)';
        $resolveCostCenter = ($selection['services'] ?? []) === ProtheusSectorService::SERVICES['opportunity'];
        $rows = $this->read(
            ProtheusSectorQueries::page($backlogAge !== '', $areaScoped, $resolveCostCenter),
            $pageParams + ['sort_by_creation' => (int)$this->sortByCreation, 'date_start' => $start,
            'date_end' => $end, 'offset' => ($page - 1) * $limit, 'fetch' => $limit + 1,
            'card_status' => $selection['status'] ?? '', 'card_type' => $selection['type'] ?? '',
            'card_service1' => $selection['services'][0] ?? '', 'card_service2' => $selection['services'][1] ?? '',
            'card_season' => $season, 'season_services' => json_encode(array_values($seasonServices), JSON_THROW_ON_ERROR)],
            ['offset' => 'integer', 'fetch' => 'integer'],
        );
        if ($backlogAge !== '') {
            foreach ($rows as $row) {
                if (($row['TJ_SITUACA'] ?? null) !== 'L' || ($row['TJ_TERMINO'] ?? null) !== 'N') {
                    throw new RuntimeException('Drill-down de backlog retornou O.S. fora da população em aberto.');
                }
            }
        }
        if ($season !== '') {
            foreach ($rows as $row) {
                $resolved = $classifier->classify(
                    $row['TJ_SERVICO'] ?? null,
                    $row['service_name'] ?? null,
                    $row['TJ_FILIAL'] ?? null,
                ) === 'ENTRESSAFRA' ? 'offseason' : 'safra';
                if ($resolved !== $season || (($selection['status'] ?? '') !== ''
                    && ($row['status'] ?? null) !== $selection['status'])) {
                    throw new RuntimeException('Drill-down de Safra/Entressafra retornou O.S. fora da população solicitada.');
                }
            }
        }
        $cardGroups = 0;
        foreach (array_merge($comparisonAggregate, $aggregate, $equipmentRanking, $historicalRankings, $backlogRows, $rows) as $index => $row) {
            $this->sectorStage = 'validation: sector result';
            $cardGroups += ($row['dimension'] ?? '') === 'cards' ? 1 : 0;
            if ((int)$row['identity_count'] > 1 || (int)$row['equipment_matches'] > 1 || (int)$row['service_matches'] > 1) {
                $this->sectorStage .= sprintf(
                    ' / identity_count=%d equipment_matches=%d service_matches=%d',
                    $row['identity_count'],
                    $row['equipment_matches'],
                    $row['service_matches'],
                );
                throw new RuntimeException('Identidade ou cadastro ambíguo.');
            }
        }
        if ($cardGroups > 4000) {
            $this->sectorStage = 'validation: aggregates / group limit';
            throw new RuntimeException('Agregação incompleta.');
        }

        return ['aggregates' => $aggregate, 'comparison_aggregates' => $comparisonAggregate,
            'equipment_ranking' => $equipmentRanking, 'historical_rankings' => $historicalRankings,
            'backlog' => $backlogRows, 'orders' => array_slice($rows, 0, $limit),
            'page' => $page, 'limit' => $limit, 'has_more' => count($rows) > $limit];
    }

    /** Bounded batch export: one SQL row per STL010 entry, never per-order hydration. */
    public function sectorEntries(array $params, string $start, string $end, array $selection, int $page, int $limit): array
    {
        $this->sectorPeriod = [$start, $end];
        try {
            return $this->sectorEntriesScoped($params, $start, $end, $selection, $page, $limit);
        } finally {
            $this->sectorPeriod = null;
        }
    }

    private function sectorEntriesScoped(array $params, string $start, string $end, array $selection, int $page, int $limit): array
    {
        if (
            $page < 1 || $limit < 1 || $page > intdiv(PHP_INT_MAX, $limit)
            || $limit > StreamingXlsxReport::BATCH_SIZE
        ) {
            throw new InvalidArgumentException('Limite de apontamentos inválido.');
        }
        $comparisonAggregate = $this->read(ProtheusSectorQueries::aggregates(), $params + [
            'include_offseason' => '1', 'offseason_services' => '[]',
        ]);
        $classifier = new PcmServiceClassifier();
        $offseason = [];
        foreach ($comparisonAggregate as $row) {
            if (($row['dimension'] ?? '') !== 'cards') continue;
            if ($row['service_name'] === null) throw new RuntimeException('ClassificaÃ§Ã£o incompleta.');
            if ($classifier->classify($row['TJ_SERVICO'], $row['service_name'], $row['TJ_FILIAL']) === 'ENTRESSAFRA') {
                $pair = ['code' => $row['TJ_SERVICO'], 'name' => $row['service_name']];
                $offseason[json_encode($pair, JSON_THROW_ON_ERROR)] = $pair;
            }
        }
        $params += ['include_offseason' => '',
            'offseason_services' => json_encode(array_values($offseason), JSON_THROW_ON_ERROR)];
        $season = $selection['season'] ?? '';
        $seasonServices = [];
        if ($season !== '') {
            $groups = 0;
            foreach ($comparisonAggregate as $row) {
                if (($row['dimension'] ?? '') !== 'cards') {
                    continue;
                }
                if (++$groups > 2000 || $row['service_name'] === null) {
                    throw new RuntimeException('Classificação incompleta.');
                }
                $resolved = $classifier->classify($row['TJ_SERVICO'], $row['service_name'], $row['TJ_FILIAL']) === 'ENTRESSAFRA' ? 'offseason' : 'safra';
                if ($resolved === $season) {
                    $seasonServices[] = ['branch' => $row['TJ_FILIAL'], 'code' => $row['TJ_SERVICO'],
                        'name' => $row['service_name']];
                }
            }
        }
        $backlogAge = $selection['backlog_age'] ?? '';
        $queryParams = $params;
        if ($season === 'offseason') $queryParams['include_offseason'] = '1';
        if ($backlogAge !== '') {
            unset($queryParams['cutoff']);
            $queryParams += ['as_of' => $selection['as_of'], 'backlog_age' => $backlogAge, 'backlog_bucket' => $backlogAge];
        }
        $rows = $this->read(ProtheusSectorQueries::entriesPage($backlogAge !== ''), $queryParams + [
            'date_start' => $start, 'date_end' => $end, 'offset' => ($page - 1) * $limit, 'fetch' => $limit + 1,
            'card_status' => $selection['status'] ?? '', 'card_type' => $selection['type'] ?? '',
            'card_service1' => $selection['services'][0] ?? '', 'card_service2' => $selection['services'][1] ?? '',
            'card_season' => $season, 'season_services' => json_encode($seasonServices, JSON_THROW_ON_ERROR),
            'entry_type' => $selection['entry_type'] ?? '', 'professional' => $selection['professional'] ?? '',
        ], ['offset' => 'integer', 'fetch' => 'integer']);
        foreach ($rows as &$row) {
            if ($backlogAge !== '' && ($row['status'] ?? null) !== 'EM ABERTO') {
                throw new RuntimeException('Exportação de backlog retornou O.S. fora da população em aberto.');
            }
            if ($season !== '') {
                $resolved = $classifier->classify(
                    $row['TJ_SERVICO'] ?? null,
                    $row['service_name'] ?? null,
                    $row['TJ_FILIAL'] ?? null,
                ) === 'ENTRESSAFRA' ? 'offseason' : 'safra';
                if ($resolved !== $season || (($selection['status'] ?? '') !== ''
                    && ($row['status'] ?? null) !== $selection['status'])) {
                    throw new RuntimeException('Exportação de Safra/Entressafra retornou O.S. fora da população solicitada.');
                }
            }
            if (
                (int)$row['identity_count'] > 1 || (int)$row['equipment_matches'] > 1
                || (int)$row['service_matches'] > 1 || (int)$row['professional_matches'] > 1
                || (int)$row['product_matches'] > 1 || (int)$row['cost_center_matches'] > 1
            ) {
                throw new RuntimeException('Identidade ou cadastro ambíguo.');
            }
            unset(
                $row['identity_count'],
                $row['equipment_matches'],
                $row['service_matches'],
                $row['professional_matches'],
                $row['product_matches'],
                $row['cost_center_matches'],
                $row['record_id'],
            );
        }
        unset($row);

        return ['entries' => array_slice($rows, 0, $limit), 'has_more' => count($rows) > $limit];
    }

    /** SQL aggregates only: 61 ranking rows or at most 2000 management groups. */
    public function dashboard(array $filters, bool $management = false, bool $unitFilter = false): array
    {
        $params = [];
        foreach (['filial', 'area', 'bem', 'servico', 'centro', 'tipo', 'situacao', 'termino'] as $key) {
            $value = $filters[$key] ?? '';
            if (!is_string($value) || strlen($value) > 100) {
                throw new InvalidArgumentException('Filtro inválido.');
            }
            $params[$key] = trim($value);
        }
        if (!$management || $unitFilter) {
            $unit = $filters['unidade'] ?? '';
            if (!is_string($unit)) {
                throw new InvalidArgumentException('Unidade invÃ¡lida.');
            }
            $params['unidade'] = ProtheusUnit::validate($unit);
        }
        if (!$management) {
            $params['offseason_services'] = $this->historicalOffseasonServices();
        }
        if ($management) {
            $params['cutoff'] = str_replace('-', '', WorkOrderSnapshotsTable::OPERATIONAL_START);
        }
        $sql = $management ? ProtheusQueries::management($unitFilter) : ProtheusQueries::dashboardAnalysis();
        $period = \App\Service\PcmPeriod::fromFilters($filters);
        if ($period !== null) {
            $sql = SectorPresentationScope::dashboardPeriod($sql, ($filters['period_mode'] ?? '') === 'default_completed');
            $params += ['dashboard_start' => $period['date_start'], 'dashboard_end' => $period['date_end']];
        }
        $rows = $this->read($sql, $params);
        if ($management && count($rows) > 2000) {
            throw new RuntimeException('Limite de grupos excedido; resultado incompleto.');
        }
        foreach ($rows as &$row) {
            if ((int)$row['identity_count'] > 1) {
                throw new RuntimeException('Identidade de OS ambígua.');
            }
            if (
                !$management && in_array($row['dimension'], ['equipment', 'generic'], true)
                && ((int)$row['equipment_matches'] !== 1 || $row['equipment_name'] === null)
            ) {
                throw new RuntimeException('Cadastro de equipamento indisponível ou ambíguo.');
            }
            if (
                !$management && $row['dimension'] === 'service'
                && ((int)$row['service_matches'] !== 1 || $row['service_name'] === null)
            ) {
                throw new RuntimeException('Cadastro de serviço indisponível ou ambíguo.');
            }
            unset($row['identity_count']);
            $row['quantity'] = (int)$row['quantity'];
        }
        unset($row);

        return $rows;
    }

    /** Current portfolio directly from SQL Server; no snapshots or resource hydration. */
    public function findOrders(?string $number = null, ?string $branch = null, ?string $equipment = null, int $page = 1, int $limit = 20, string $costCenter = '', string $dateStart = '', string $dateEnd = '', bool $export = false, string $area = '', string $costCenterMode = '', string $service = '', string $type = '', string $situation = '', string $ending = '', string $historical = '', string $unit = '', string $equipmentName = '', string $analytical = '', string $safra = '', bool $includeTotal = false): array
    {
        if ($page < 1 || $limit < 1 || $page > intdiv(PHP_INT_MAX, $limit) || $limit > ($export ? StreamingXlsxReport::BATCH_SIZE : 100)) {
            throw new InvalidArgumentException('Paginação inválida.');
        }
        $params = ['offset' => ($page - 1) * $limit, 'fetch' => $limit + 1];
        foreach (['numero' => $number, 'filial' => $branch, 'bem' => $equipment] as $key => $value) {
            if ($value !== null) {
                if (strlen($value) > 100) {
                    throw new InvalidArgumentException('Filtro inválido.');
                }
                $params[$key] = rtrim($value, ' ');
            }
        }
        if (!in_array($costCenterMode, ['', 'exact', 'blank', 'null'], true)) {
            throw new InvalidArgumentException('Filtro de centro de custo inválido.');
        }
        if (!in_array($historical, ['', '1'], true)) {
            throw new InvalidArgumentException('Escopo histÃ³rico invÃ¡lido.');
        }
        if (!in_array($safra, ['', '1'], true)) throw new InvalidArgumentException('Escopo de Safra invÃ¡lido.');
        if (!in_array($analytical, ['', '1'], true)) {
            throw new InvalidArgumentException('Escopo analítico inválido.');
        }
        $unit = ProtheusUnit::validate($unit);
        if ($historical === '1' && $unit === ProtheusUnit::OTHER) {
            throw new InvalidArgumentException('A visão histórica não inclui Outros / Sem unidade.');
        }
        if (strlen($equipmentName) > 202) {
            throw new InvalidArgumentException('Nome do equipamento invÃ¡lido.');
        }
        $extraFilters = $costCenter !== '' || $costCenterMode !== '' || $dateStart !== '' || $dateEnd !== ''
            || $area !== '' || $service !== '' || $type !== '' || $situation !== '' || $ending !== ''
            || $historical !== '' || $safra !== '' || $analytical !== '' || $equipmentName !== '' || $unit !== '';
        if ($extraFilters) {
            $params += ['centro' => $costCenter, 'centro_modo' => $costCenterMode, 'area' => $area,
                'servico' => $service, 'tipo' => $type, 'situacao' => $situation, 'termino' => $ending,
                'date_start' => $dateStart, 'date_end' => $dateEnd, 'nome_bem' => $equipmentName,
                'unidade' => $unit, 'analitico' => $analytical];
            if ($historical === '1' || $safra === '1') {
                $params['offseason_services'] = $this->historicalOffseasonServices();
            }
        }
        $ordersQuery = static function (...$arguments) use ($situation): string {
            $sql = ProtheusQueries::orders(...$arguments);

            return $situation === 'C' ? ProtheusQueries::canceledHistory($sql) : $sql;
        };
        $rows = $this->read(
            $ordersQuery(
                $number !== null,
                $branch !== null,
                $equipment !== null,
                $extraFilters,
                $historical === '1',
                $safra === '1',
            ),
            $params + ['sort_by_creation' => (int)$this->sortByCreation],
            ['offset' => 'integer', 'fetch' => 'integer'],
        );
        foreach ($rows as &$row) {
            if ((int)$row['identity_count'] > 1 || (int)$row['equipment_matches'] > 1 || (int)$row['service_matches'] > 1) {
                throw new RuntimeException('Identidade ou cadastro ambíguo no Protheus.');
            }
            unset($row['identity_count'], $row['equipment_matches'], $row['service_matches']);
        }
        unset($row);

        $total = null;
        if ($includeTotal && !$export) {
            $countParams = $params;
            unset($countParams['offset'], $countParams['fetch']);
            $aggregate = $this->read($ordersQuery(
                $number !== null, $branch !== null, $equipment !== null, $extraFilters,
                $historical === '1', $safra === '1', true,
            ), $countParams);
            $total = (int)($aggregate[0]['total'] ?? 0);
        }

        return ['total' => $total, 'orders' => array_slice($rows, 0, $limit), 'page' => $page, 'limit' => $limit, 'has_more' => count($rows) > $limit];
    }

    public function generalEntries(array $filters, int $page, int $limit): array
    {
        if (
            $page < 1 || $limit < 1 || $page > intdiv(PHP_INT_MAX, $limit)
            || $limit > StreamingXlsxReport::BATCH_SIZE
        ) {
            throw new InvalidArgumentException('Paginação inválida.');
        }
        $filters['offseason_services'] = (($filters['historico'] ?? '') === '1' || ($filters['safra'] ?? '') === '1')
            ? $this->historicalOffseasonServices() : '[]';
        $sql = ($filters['situacao'] ?? '') === 'C' ? ProtheusQueries::canceledHistory(ProtheusQueries::generalEntries()) : ProtheusQueries::generalEntries();
        $rows = $this->read($sql, $filters + [
            'offset' => ($page - 1) * $limit, 'fetch' => $limit + 1,
        ], ['offset' => 'integer', 'fetch' => 'integer']);
        foreach ($rows as &$row) {
            if (
                (int)$row['identity_count'] > 1 || (int)$row['equipment_matches'] > 1 || (int)$row['service_matches'] > 1
                || (int)$row['professional_matches'] > 1 || (int)$row['product_matches'] > 1
                || (int)$row['cost_center_matches'] > 1
            ) {
                throw new RuntimeException('Identidade ou cadastro ambíguo.');
            }
            unset($row['identity_count'], $row['equipment_matches'], $row['service_matches'], $row['professional_matches'], $row['product_matches'], $row['cost_center_matches']);
        }
        unset($row);

        return ['entries' => array_slice($rows, 0, $limit), 'has_more' => count($rows) > $limit];
    }

    /** Classifies resolved service definitions once and passes exact branch/code pairs to historical SQL. */
    private function historicalOffseasonServices(): string
    {
        if ($this->historicalOffseasonServices !== null) {
            return $this->historicalOffseasonServices;
        }
        $rows = $this->read(ProtheusQueries::historicalServiceDefinitions());
        if (count($rows) > 2000) {
            throw new RuntimeException('DefiniÃ§Ãµes de serviÃ§o incompletas.');
        }
        $classifier = new PcmServiceClassifier();
        $services = [];
        foreach ($rows as $row) {
            if ((int)($row['service_matches'] ?? 0) !== 1 || ($row['service_name'] ?? null) === null) {
                throw new RuntimeException('Cadastro de serviÃ§o indisponÃ­vel ou ambÃ­guo.');
            }
            if ($classifier->classify($row['TJ_SERVICO'], $row['service_name'], $row['TJ_FILIAL']) === 'ENTRESSAFRA') {
                $services[] = ['branch' => rtrim((string)$row['TJ_FILIAL']),
                    'code' => rtrim((string)$row['TJ_SERVICO'])];
            }
        }

        return $this->historicalOffseasonServices = json_encode($services, JSON_THROW_ON_ERROR);
    }

    public function findOrderIdentity(string $numero, string $filial): ?array
    {
        return $this->one(ProtheusQueries::ORDER_IDENTITY, ['numero' => $numero, 'filial' => $filial]);
    }

    /** Returns original Protheus fields; unknown field semantics are deliberately not inferred. */
    public function findOrder(string $numero, ?string $filial = null): ?array
    {
        $numero = trim($numero);
        if ($numero === '' || strlen($numero) > 50 || preg_match('/^[0-9A-Za-z]+$/D', $numero) !== 1) {
            throw new InvalidArgumentException('Número da OS inválido. Preserve os zeros à esquerda.');
        }
        $params = ['numero' => $numero];
        $sql = ProtheusQueries::ORDER;
        if ($filial !== null) {
            $params['filial'] = rtrim($filial);
            $sql = ProtheusQueries::ORDER_BRANCH;
        }
        $order = $this->one($sql, $params);
        if ($order === null) {
            return null;
        }
        $description = $order['pcm_descricao'];
        unset($order['TJ_OBSERVA'], $order['pcm_descricao']);
        $result = [
            'numero' => $numero,
            'dados_principais' => $order,
            'descricao' => $description,
            'equipamento' => $this->master(ProtheusQueries::EQUIPMENT_BRANCH, $order['TJ_CODBEM'], $order['TJ_FILIAL']),
            'servico' => $this->master(ProtheusQueries::SERVICE_BRANCH, $order['TJ_SERVICO'], $order['TJ_FILIAL']),
            'mao_de_obra' => [],
            'materiais' => [],
            'outros_apontamentos' => [],
        ];
        $entries = $this->read(ProtheusQueries::ENTRIES, ['numero' => $numero, 'filial' => $order['TJ_FILIAL']]);
        $result['description_sources'] = [];
        $result['original_description'] = OrderDescriptions::text($description);
        $professionals = [];
        $products = [];
        foreach ($entries as $entry) {
            $code = $entry['TL_CODIGO'];
            switch ($entry['TL_TIPOREG']) {
                case 'M':
                    if (!array_key_exists($code, $professionals)) {
                        $professionals[$code] = $this->master(ProtheusQueries::PROFESSIONAL_BRANCH, $code, $order['TJ_FILIAL']);
                    }
                    $result['mao_de_obra'][] = [
                        'apontamento' => $entry,
                        'profissional' => $professionals[$code],
                    ];
                    break;
                case 'P':
                    if (!array_key_exists($code, $products)) {
                        $products[$code] = $this->master(ProtheusQueries::PRODUCT_BRANCH, $code, $order['TJ_FILIAL']);
                    }
                    $result['materiais'][] = [
                        'apontamento' => $entry,
                        'produto' => $products[$code],
                    ];
                    break;
                default:
                    $result['outros_apontamentos'][] = $entry;
            }
            $text = OrderDescriptions::text($entry['pcm_entry_description'] ?? null);
            if ($text !== null) {
                $result['description_sources'][] = ['source' => 'Descrição do apontamento', 'text' => $text,
                    'date' => $entry['TL_DTINICI'] ?? null,
                    'professional' => $entry['TL_TIPOREG'] === 'M' ? ($professionals[$code]['T1_NOME'] ?? null) : null];
            }
        }
        $result['descricao'] = OrderDescriptions::forOrder($result['original_description'], $order['TJ_CODBEM'],
            $result['equipamento']['T9_NOME'] ?? null, $result['equipamento']['T9_CODFAMI'] ?? null);
        // Optional catalog failures never hide the order, labor, materials or original text.
        $result['task_activity_rows'] = [];
        $result['task_activities_available'] = false;
        try {
            $permissions = $this->read(OrderDescriptionQueries::PERMISSIONS)[0] ?? [];
            $result['task_activity_rows'] = $this->read(OrderTaskQueries::recorded(
                (int)($permissions['task_catalog_select'] ?? 0) === 1,
                (int)($permissions['stage_catalog_select'] ?? 0) === 1,
            ), ['numero' => $numero, 'filial' => $order['TJ_FILIAL']]);
            $result['task_activities_available'] = true;
        } catch (\Throwable) {
            // The separate activity section reports this source as unavailable.
        }
        $result['executed_service'] = '';
        $result['executed_service_available'] = false;
        try {
            $identities = [['branch' => $order['TJ_FILIAL'], 'number' => $numero]];
            $execution = \App\Service\ActionPlanExecution::attach($identities, $this->actionPlanExecution($identities));
            $result['executed_service'] = $execution[0]['executed_service'];
            $result['executed_service_available'] = true;
        } catch (\Throwable) {
            // An optional source failure must not hide the rest of the order.
        }
        return $result;
    }

    /**
     * One bounded page of STJ010, without resource hydration or a global COUNT.
     * null branch includes all branches explicitly identified in each returned row.
     *
     * @return array{equipment_code: string, branch: ?string, page: int, limit: int,
     *   has_more: bool, orders: array, user_columns: array}
     */
    public function findEquipmentHistory(string $equipmentCode, ?string $branch = null, int $page = 1, int $limit = 20, string $unit = ''): array
    {
        $equipmentCode = rtrim($equipmentCode, ' ');
        $branch = $branch === null ? null : rtrim($branch, ' ');
        if ($equipmentCode === '' || strlen($equipmentCode) > 100 || ($branch !== null && strlen($branch) > 100)) {
            throw new InvalidArgumentException('Código de bem ou filial inválido.');
        }
        if ($page < 1 || $limit < 1 || $limit > 100 || $page > intdiv(PHP_INT_MAX, $limit)) {
            throw new InvalidArgumentException('Use página positiva e limite entre 1 e 100.');
        }
        $unit = ProtheusUnit::validate($unit);
        $this->historyUserColumns ??= $this->read(ProtheusQueries::HISTORY_USER_COLUMNS)[0];
        $params = ['bem' => $equipmentCode, 'offset' => ($page - 1) * $limit, 'fetch' => $limit + 1];
        if ($branch !== null) {
            $params['filial'] = $branch;
        }
        if ($unit !== '') $params['unit'] = $unit;
        $rows = $this->read(ProtheusQueries::equipmentHistory(
            $branch !== null,
            $this->historyUserColumns['inicio'] !== null,
            $this->historyUserColumns['fim'] !== null,
            $unit !== '',
        ), $params, ['offset' => 'integer', 'fetch' => 'integer']);
        $hasMore = count($rows) > $limit;
        $identities = [];
        foreach ($rows as &$row) {
            if ((int)$row['equipment_matches'] > 1 || (int)$row['service_matches'] > 1) {
                throw new RuntimeException('Cadastro ambíguo no histórico do equipamento.');
            }
            $key = json_encode([$row['TJ_FILIAL'], $row['TJ_ORDEM']], JSON_THROW_ON_ERROR);
            if ((int)$row['identity_count'] > 1 || isset($identities[$key])) {
                throw new RuntimeException('Identidade de OS duplicada no histórico do equipamento.');
            }
            $identities[$key] = true;
            unset($row['equipment_matches'], $row['service_matches'], $row['identity_count']);
        }
        unset($row);

        return [
            'equipment_code' => $equipmentCode, 'branch' => $branch, 'page' => $page,
            'limit' => $limit, 'has_more' => $hasMore, 'orders' => array_slice($rows, 0, $limit),
            'user_columns' => [
                'TJ_USUAINI' => $this->historyUserColumns['inicio'] !== null,
                'TJ_USUAFIM' => $this->historyUserColumns['fim'] !== null,
            ],
        ];
    }

    /** Same local/shared priority as history, never another nonblank branch. */
    private function master(string $sql, string $code, string $branch): ?array
    {
        $row = $this->one($sql, ['codigo' => $code, 'filial' => $branch]);

        return $row ?? ($branch !== '' ? $this->one($sql, ['codigo' => $code, 'filial' => '']) : null);
    }

    private function one(string $sql, array $params): ?array
    {
        $rows = $this->read($sql, $params);
        if (count($rows) > 1) {
            throw new RuntimeException('Chave Protheus ambígua. Informe --filial para a OS; valide o compartilhamento dos cadastros se persistir.');
        }

        return $rows[0] ?? null;
    }

    /**
     * Shared read boundary for detail and future paginated equipment-history queries.
     * Future SQL must also be registered in ProtheusQueries; history should call read()
     * directly rather than findOrder() per row (which loads all resource entries).
     */
    private function read(string $sql, array $params = [], array $types = []): array
    {
        if ($this->auditSelection !== [] && ($this->auditSelection['order_status'] !== '' || $this->auditSelection['initial_user'] !== '')) {
            $scoped = OrderAuditSelection::apply($sql, $this->auditSelection['order_status'], $this->auditSelection['initial_user'] !== '');
            if ($scoped !== $sql) {
                $sql = $scoped;
                if ($this->auditSelection['initial_user'] !== '') $params['audit_initial_user'] = $this->auditSelection['initial_user'];
            }
        }
        if ($this->checklistService !== null) {
            $scoped = ChecklistServiceFilter::apply($sql);
            if ($scoped !== $sql) {
                $sql = $scoped;
                $params += ['checklist_service' => $this->checklistService, 'checklist_service_code' => $this->checklistService];
            }
        }
        if ($this->plannedPeriod !== null) {
            $scoped = SectorPresentationScope::dashboardPeriod($sql);
            if ($scoped !== $sql) {
                $sql = $scoped;
                $params += ['dashboard_start' => $this->plannedPeriod['date_start'],
                    'dashboard_end' => $this->plannedPeriod['date_end']];
            }
        }
        if ($this->sectorPeriod !== null && $this->sectorPeriod !== ['', '']) {
            $scoped = SectorPresentationScope::period($sql);
            if ($scoped !== $sql) {
                $sql = $scoped;
                $params += ['sector_start' => $this->sectorPeriod[0], 'sector_start_value' => $this->sectorPeriod[0],
                    'sector_end' => $this->sectorPeriod[1], 'sector_end_value' => $this->sectorPeriod[1]];
            }
        }
        if ($this->equipmentSubstring !== null && $this->equipmentSubstring !== '') {
            $filteredSql = EquipmentLookupQueries::withSubstring($sql);
            if ($filteredSql !== $sql) {
                $sql = $filteredSql;
                $params['equipment_pattern'] = $this->equipmentSubstring;
                $params['equipment_name_pattern'] = $this->equipmentSubstring;
            }
        }
        if ($this->areaScope !== null) {
            $scopedSql = ProtheusQueries::withAreaScope($sql);
            if ($scopedSql !== $sql) {
                $sql = $scopedSql;
                $params['scope_area'] = $this->areaScope;
            }
        }
        if (in_array($params['area'] ?? $params['scope_area'] ?? $this->areaScope, ['ELETRI', 'INSTRU'], true)) $sql = SectorPresentationScope::areas($sql);
        if ($this->deadline !== null && microtime(true) >= $this->deadline) {
            throw new RuntimeException('Tempo de consulta complementar excedido.');
        }
        if ($this->drilldownNumber !== '') {
            $filtered = OrderAuditSelection::withDrilldownNumber($sql);
            if ($filtered !== $sql) {
                $sql = $filtered;
                $params['drilldown_number'] = $this->drilldownNumber;
            }
        }
        if (ReclassificationQueries::applicable($sql)) {
            $this->effectiveAreas ??= json_encode(($this->reclassifications ?? new \App\Service\OrderReclassificationService())->activeMap(), JSON_THROW_ON_ERROR);
            if ($this->effectiveAreas !== '[]') {
                $sql = ReclassificationQueries::apply($sql);
                $params['pcm_areas'] = $this->effectiveAreas;
            }
        }
        $statement = $this->connection->execute($sql, $params, $types + array_fill_keys(array_keys($params), 'string'));
        try {
            $rows = $statement->fetchAll('assoc');
        } finally {
            $statement->closeCursor();
        }
        foreach ($rows as &$row) {
            foreach ($row as $field => &$value) {
                // Stage observations are employee text; preserve their trailing spaces verbatim.
                if (is_string($value) && $field !== 'executed_observation') {
                    $value = rtrim($value, ' ');
                }
            }
            unset($value);
        }
        unset($row);

        return $rows;
    }
}
