<?php
declare(strict_types=1);

namespace App\Service;

use App\Service\Protheus\ProtheusRepository;
use App\Service\Protheus\ProtheusUnit;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;

final class ActionPlanService
{
    public function __construct(private readonly ?ProtheusRepository $repository = null)
    {
    }
    public static function period(array $query): array
    {
        $dates = [];
        foreach (['date_start', 'date_end'] as $key) {
            $value = $query[$key] ?? null;
            if (!is_string($value) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) {
                throw new InvalidArgumentException('Informe as datas inicial e final.');
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01') {
                throw new InvalidArgumentException('Informe datas válidas a partir de 01/01/1900.');
            }
            $dates[$key] = $value;
        }
        if ($dates['date_start'] > $dates['date_end']) {
            throw new InvalidArgumentException('A data final deve ser igual ou posterior à inicial.');
        }

        return $dates;
    }

    public function load(array $query): array
    {
        $period = self::period($query);
        $unit = ProtheusUnit::validate($query['unidade'] ?? ProtheusUnit::ALL);
        $started = hrtime(true);
        $repository = $this->repository ?? new ProtheusRepository();
        if (isset($query['order_status']) || isset($query['initial_user'])) $repository = $repository->withAuditSelection($query);
        $rows = $repository->actionPlan($period['date_start'], $period['date_end'], $unit);
        \Cake\Log\Log::info('ActionPlan stage=query ms=' . round((hrtime(true) - $started) / 1e6, 1) . ' rows=' . count($rows));
        $started = hrtime(true);
        $orders = $this->group($rows);
        \Cake\Log\Log::info('ActionPlan stage=group ms=' . round((hrtime(true) - $started) / 1e6, 1) . ' orders=' . count($orders));
        $started = hrtime(true);
        $stages = $repository->actionPlanExecution($orders);
        $orders = ActionPlanExecution::attach($orders, $stages);
        \Cake\Log\Log::info('ActionPlan stage=execution ms=' . round((hrtime(true) - $started) / 1e6, 1) . ' observations=' . count($stages));

        return $orders;
    }

    /** SQL orders all active entries chronologically; only M entries contribute mechanics. */
    public function group(array $rows): array
    {
        $orders = [];
        $employees = [];
        $names = [];
        $tasks = [];
        foreach ($rows as $row) {
            if (\App\Service\Protheus\OrderDescriptions::usesEquipmentDescription(
                $row['TJ_CODBEM'] ?? null, $row['equipment_family'] ?? null
            )) {
                continue;
            }
            foreach (['identity_count', 'cost_center_matches', 'equipment_matches', 'service_matches', 'professional_matches', 'task_matches'] as $field) {
                if ((int)($row[$field] ?? 0) > 1) {
                    throw new DomainException('Há cadastros ambíguos no TOTVS. Nenhum arquivo foi gerado.');
                }
            }
            $key = json_encode([$row['TJ_FILIAL'], $row['TJ_ORDEM']], JSON_THROW_ON_ERROR);
            if (!isset($orders[$key])) {
                $orders[$key] = [
                    'branch' => (string)$row['TJ_FILIAL'],
                    'number' => (string)$row['TJ_ORDEM'], 'date' => $row['reference_date'],
                    'sector' => \App\Model\Table\MaintenanceAreasTable::FRIENDLY_NAMES[$row['reclassified_area'] ?? ''] ?? trim((string)$row['cost_center_name']),
                    'original_area' => $row['original_area'] ?? null,
                    'equipment' => trim((string)$row['equipment_name']),
                    'equipment_family' => $row['equipment_family'] ?? null,
                    'equipment_code' => trim((string)($row['TJ_CODBEM'] ?? '')),
                    'maintenance_area_code' => trim((string)($row['TJ_CODAREA'] ?? '')),
                    'cost_center_code' => trim((string)($row['TJ_CCUSTO'] ?? '')),
                    'service_code' => trim((string)($row['TJ_SERVICO'] ?? '')),
                    'TJ_SITUACA' => $row['TJ_SITUACA'] ?? null,
                    'TJ_TERMINO' => $row['TJ_TERMINO'] ?? null,
                    'original_description' => $row['description'] ?? null,
                    'closure_metadata' => array_intersect_key($row, array_flip(['TJ_USUAINI', 'TJ_USUAFIM', 'TJ_USUARIO', 'TJ_DTMRFIM', 'TJ_HOMRFIM', 'TJ_DTPRFIM', 'TJ_HOPRFIM'])),
                    'description' => $this->descriptionText($row['description'] ?? null),
                    'service' => trim((string)$row['service_name']),
                    'status' => trim((string)($row['TJ_SITUACA'] ?? '')) === 'C' ? 'Cancelada' : (\App\Service\Protheus\ProtheusOperationalEligibility::isClosed($row['TJ_SITUACA'] ?? null, $row['TJ_TERMINO']) ? 'Finalizada' : 'Aberta'),
                    'mechanics' => '',
                ];
            }
            if ($orders[$key]['description'] === '') {
                // Keep the first nonblank entry text; an O.S. description always takes precedence.
                $orders[$key]['description'] = $this->descriptionText($row['entry_description'] ?? null);
            }
            $task = trim((string)($row['TL_TAREFA'] ?? ''));
            if ($task !== '') {
                $description = $this->descriptionText($row['task_description'] ?? null);
                $tasks[$key][$task] = $task . ($description !== '' ? ' — ' . $description : '');
            }
            $code = trim((string)($row['TL_CODIGO'] ?? ''));
            $name = trim((string)($row['professional_name'] ?? ''));
            if (($row['TL_TIPOREG'] ?? null) === 'M' && $code !== '' && $name !== '' && !isset($employees[$key][$code])) {
                $employees[$key][$code] = true;
                $names[$key][$name] = $name;
            }
        }
        foreach ($orders as $key => &$order) {
            $order['mechanics'] = implode(' / ', $names[$key] ?? []);
            $order['tasks'] = implode("\n", $tasks[$key] ?? []);
            if ($order['description'] === '') {
                $order['description'] = $this->descriptionText($order['service']);
            }
            if ($order['description'] === '') $order['description'] = \App\Service\Protheus\OrderDescriptions::MISSING;
        }
        unset($order);

        return array_values($orders);
    }

    /** Reject opaque binary/control payloads; keep readable text and its internal whitespace. */
    private function descriptionText(mixed $value): string
    {
        $text = str_replace("\0", '', (string)$value);
        if (!mb_check_encoding($text, 'UTF-8')) {
            return '';
        }
        $controls = preg_match_all('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text);
        if ($controls > strlen($text) / 10) {
            return '';
        }
        // Isolated control bytes must not discard an otherwise useful O.S. description.
        $text = preg_replace('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        $text = preg_replace('/^[\p{Z}\s\x{FEFF}]+|[\p{Z}\s\x{FEFF}]+$/u', '', $text);

        return preg_match('/[\p{L}\p{N}]/u', $text) === 1 ? $text : '';
    }
}
