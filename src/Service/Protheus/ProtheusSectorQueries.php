<?php
declare(strict_types=1);

namespace App\Service\Protheus;

/** Fixed sector SQL only. No caller-supplied SQL fragments or identifiers. */
final class ProtheusSectorQueries
{
    /** Distinct location codes and official CTT names for open opportunity stops. */
    public static function opportunityCostCenters(bool $area = false): string
    {
        $areaFilter = $area ? ' AND j.TJ_CODAREA = CAST(:area AS VARCHAR(100))' : '';

        return 'SELECT RTRIM(j.TJ_CCUSTO) AS code, '
            . 'COALESCE(MAX(NULLIF(LTRIM(RTRIM(c.CTT_DESC01)), \'' . '\')), RTRIM(j.TJ_CCUSTO)) AS name '
            . 'FROM dbo.STJ010 j LEFT JOIN dbo.CTT010 c ON c.CTT_FILIAL = j.TJ_FILIAL '
            . 'AND c.CTT_CUSTO = j.TJ_CCUSTO AND c.D_E_L_E_T_ <> \'' . '*\' '
            . 'WHERE j.D_E_L_E_T_ <> \'' . '*\' AND (' . ProtheusOperationalEligibility::OPEN . ') '
            . 'AND j.TJ_SERVICO IN (CAST(:service1 AS VARCHAR(100)), CAST(:service2 AS VARCHAR(100))) '
            . "AND NULLIF(LTRIM(RTRIM(j.TJ_CCUSTO)), '') IS NOT NULL"
            . $areaFilter . ' GROUP BY j.TJ_CCUSTO ORDER BY name, code';
    }

    private const BASE = <<<'SQL'
WITH scoped AS (
    SELECT j.R_E_C_N_O_ AS record_id, j.TJ_FILIAL, j.TJ_ORDEM, j.TJ_CODBEM, j.TJ_SERVICO,
        j.TJ_TIPO, j.TJ_CODAREA, j.TJ_CCUSTO, j.TJ_SITUACA, j.TJ_TERMINO,
        j.TJ_CODAREA AS original_area, j.I_N_S_D_T_ AS created_at,
        CONVERT(VARCHAR(MAX), j.TJ_OBSERVA) AS descricao,
        TRY_CONVERT(date, NULLIF(j.TJ_DTMPINI, ''), 112) AS planned_date,
        {{INDICATOR_DATE}} AS indicator_date,
        CASE WHEN LEN(RTRIM(j.TJ_DTORIGI)) = 8 AND RTRIM(j.TJ_DTORIGI) NOT LIKE '%[^0-9]%'
            THEN TRY_CONVERT(date, j.TJ_DTORIGI, 112) END AS origin_date,
        j.TJ_HOMPINI, j.TJ_DTPRINI, j.TJ_HOPRINI,
        j.TJ_DTMRINI, j.TJ_HOMRINI, j.TJ_DTMRFIM, j.TJ_HOMRFIM,
        CASE WHEN j.TJ_TERMINO = 'S' THEN 'FECHADA' ELSE 'EM ABERTO' END AS status,
        COUNT_BIG(*) OVER (PARTITION BY j.TJ_FILIAL, j.TJ_ORDEM) AS identity_count
    FROM dbo.STJ010 j
    WHERE j.D_E_L_E_T_ <> '*'{{AREA_SCOPE}}
      AND (
SQL
        . ProtheusOperationalEligibility::NOT_CANCELED . <<<'SQL'
)
      AND ({{ELIGIBILITY_SCOPE}})
), named AS (
    SELECT j.*,
        CASE WHEN bl.matches > 0 THEN bl.name ELSE bs.name END AS equipment_name,
        CASE WHEN bl.matches > 0 THEN bl.family ELSE bs.family END AS equipment_family,
        CASE WHEN bl.matches > 0 THEN bl.matches ELSE bs.matches END AS equipment_matches,
        CASE WHEN sl.matches > 0 THEN sl.name ELSE ss.name END AS service_name,
        CASE WHEN sl.matches > 0 THEN sl.matches ELSE ss.matches END AS service_matches
    FROM scoped j
    OUTER APPLY (SELECT COUNT(*) AS matches, MAX(b.T9_NOME) AS name, MAX(b.T9_CODFAMI) AS family FROM dbo.ST9010 b
        WHERE b.T9_CODBEM = j.TJ_CODBEM AND b.T9_FILIAL = j.TJ_FILIAL AND b.D_E_L_E_T_ <> '*') bl
    OUTER APPLY (SELECT COUNT(*) AS matches, MAX(b.T9_NOME) AS name, MAX(b.T9_CODFAMI) AS family FROM dbo.ST9010 b
        WHERE b.T9_CODBEM = j.TJ_CODBEM AND b.T9_FILIAL = '' AND b.D_E_L_E_T_ <> '*') bs
    OUTER APPLY (SELECT COUNT(*) AS matches, MAX(s.T4_NOME) AS name FROM dbo.ST4010 s
        WHERE s.T4_SERVICO = j.TJ_SERVICO AND s.T4_FILIAL = j.TJ_FILIAL AND s.D_E_L_E_T_ <> '*') sl
    OUTER APPLY (SELECT COUNT(*) AS matches, MAX(s.T4_NOME) AS name FROM dbo.ST4010 s
        WHERE s.T4_SERVICO = j.TJ_SERVICO AND s.T4_FILIAL = '' AND s.D_E_L_E_T_ <> '*') ss
), filtered AS (
    SELECT n.* FROM named n
    CROSS JOIN (SELECT CAST(:filial AS VARCHAR(100)) AS filial, CAST(:status AS VARCHAR(20)) AS status,
        CAST(:equipment AS VARCHAR(100)) AS equipment, CAST(:service AS VARCHAR(100)) AS service,
        CAST(:service_name AS VARCHAR(255)) AS service_name, CAST(:cost_center AS VARCHAR(100)) AS cost_center,
        CAST(:maintenance_type AS VARCHAR(100)) AS maintenance_type, CAST(:q AS VARCHAR(450)) AS q,
        CAST(:unit AS VARCHAR(20)) AS unit, CAST(:include_offseason AS VARCHAR(1)) AS include_offseason,
        CAST(:offseason_services AS NVARCHAR(MAX)) AS offseason_services) f
    WHERE (f.filial = '' OR n.TJ_FILIAL = f.filial) AND (f.status = '' OR n.status = f.status)
        AND (f.equipment = '' OR n.TJ_CODBEM = f.equipment) AND (f.service = '' OR n.TJ_SERVICO = f.service)
        AND (f.service_name = '' OR n.service_name = f.service_name)
        AND (f.cost_center = '' OR n.TJ_CCUSTO = f.cost_center)
        AND (f.maintenance_type = '' OR n.TJ_TIPO = f.maintenance_type)
        AND {{UNIT_SCOPE}}
        AND (f.include_offseason = '1' OR NOT EXISTS (
            SELECT 1 FROM OPENJSON(f.offseason_services)
            WITH (code VARCHAR(100) '$.code', name VARCHAR(255) '$.name') offseason
            WHERE offseason.code = n.TJ_SERVICO AND offseason.name = n.service_name
        ))
        AND (f.q = '' OR n.TJ_ORDEM LIKE f.q ESCAPE '~' OR n.TJ_CODBEM LIKE f.q ESCAPE '~'
            OR n.equipment_name LIKE f.q ESCAPE '~' OR n.TJ_SERVICO LIKE f.q ESCAPE '~'
            OR n.service_name LIKE f.q ESCAPE '~')
)
SQL;

    private static function base(
        bool $area,
        string $eligibility = ProtheusOperationalEligibility::OPERATIONAL,
    ): string
    {
        return str_replace(
            ['{{AREA_SCOPE}}', '{{UNIT_SCOPE}}', '{{ELIGIBILITY_SCOPE}}', '{{INDICATOR_DATE}}'],
            [$area ? ' AND j.TJ_CODAREA = CAST(:area AS VARCHAR(100))' : '',
                ProtheusUnit::predicate('n.TJ_CCUSTO', 'f.unit'), $eligibility, \App\Service\PcmPeriod::sqlDate()],
            self::BASE,
        );
    }

    public static function aggregates(bool $area = true): string
    {
        return self::base($area) . <<<'SQL'

, grouped AS (
    SELECT CASE WHEN GROUPING(status) = 0 THEN 'cards' ELSE 'total' END AS dimension,
        TJ_FILIAL, status, TJ_TIPO, NULL AS TJ_CODBEM, NULL AS equipment_name,
        TJ_SERVICO, service_name, NULL AS TJ_CCUSTO,
        COUNT_BIG(*) AS quantity, MAX(identity_count) AS identity_count,
        MAX(equipment_matches) AS equipment_matches, MAX(service_matches) AS service_matches,
        SUM(CAST(CASE WHEN TRY_CONVERT(date, NULLIF(TJ_DTPRINI, ''), 112) IS NULL THEN 1 ELSE 0 END AS BIGINT)) AS missing_start
    FROM filtered
    GROUP BY GROUPING SETS ((), (TJ_FILIAL, status, TJ_TIPO, TJ_SERVICO, service_name))
), ranked AS (
    SELECT g.*, ROW_NUMBER() OVER (PARTITION BY dimension ORDER BY quantity DESC, TJ_FILIAL,
        status, TJ_TIPO, TJ_CODBEM, TJ_SERVICO, TJ_CCUSTO) AS position FROM grouped g
    UNION ALL
    SELECT 'total', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, CAST(0 AS BIGINT), 0, 0, 0, 0, 1
    WHERE NOT EXISTS (SELECT 1 FROM grouped)
)
SELECT dimension, TJ_FILIAL, status, TJ_TIPO, TJ_CODBEM, equipment_name, TJ_SERVICO, service_name,
    TJ_CCUSTO, quantity, identity_count, equipment_matches, service_matches, missing_start
FROM ranked WHERE (dimension = 'cards' AND position <= 2001) OR (dimension <> 'cards' AND position <= 10)
ORDER BY dimension, position
OPTION (RECOMPILE)
SQL;
    }

    /** Physical Top 10 plus the explicit generic-equipment audit population. */
    public static function equipmentRanking(bool $area = true): string
    {
        $operationalScope = '      AND (' . ProtheusOperationalEligibility::OPERATIONAL . ')';
        $allValid = str_replace($operationalScope, '', self::base($area));

        return $allValid . <<<'SQL'

, grouped AS (
    SELECT CASE WHEN
SQL
        . ProtheusGenericEquipment::predicate('TJ_FILIAL', 'TJ_CODBEM') . <<<'SQL'
        THEN 'generic' ELSE 'equipment' END AS dimension,
        TJ_FILIAL, TJ_CODBEM, equipment_name, COUNT_BIG(*) AS quantity,
        MAX(identity_count) AS identity_count, MAX(equipment_matches) AS equipment_matches,
        MAX(service_matches) AS service_matches
    FROM filtered
    WHERE
SQL
        . ProtheusGenericEquipment::predicate('TJ_FILIAL', 'TJ_CODBEM') . <<<'SQL'
       OR (NULLIF(LTRIM(RTRIM(TJ_CODBEM)), '') IS NOT NULL
        AND NULLIF(LTRIM(RTRIM(equipment_name)), '') IS NOT NULL
        AND NULLIF(LTRIM(RTRIM(TJ_CCUSTO)), '') IS NOT NULL)
    GROUP BY TJ_FILIAL, TJ_CODBEM, equipment_name
), ranked AS (
    SELECT grouped.*, ROW_NUMBER() OVER (
        PARTITION BY dimension ORDER BY quantity DESC, TJ_FILIAL, TJ_CODBEM, equipment_name
    ) AS position FROM grouped
)
SELECT dimension, TJ_FILIAL, TJ_CODBEM, equipment_name, quantity,
    identity_count, equipment_matches, service_matches
FROM ranked
WHERE (dimension = 'equipment' AND position <= 10) OR dimension = 'generic'
ORDER BY dimension, position
OPTION (RECOMPILE)
SQL;
    }

    /** Cost-center Top 10 and maintenance distribution from the same all-valid scope. */
    public static function historicalRankings(bool $area = true): string
    {
        $operationalScope = '      AND (' . ProtheusOperationalEligibility::OPERATIONAL . ')';
        $allValid = str_replace($operationalScope, '', self::base($area));

        return $allValid . <<<'SQL'

, grouped AS (
    SELECT CASE WHEN GROUPING(TJ_CCUSTO) = 0 THEN 'costCenters'
        WHEN GROUPING(TJ_TIPO) = 0 THEN 'maintenance' ELSE 'services' END AS dimension,
        TJ_FILIAL, TJ_CCUSTO, TJ_TIPO, TJ_SERVICO, service_name,
        COUNT_BIG(*) AS quantity, MAX(identity_count) AS identity_count,
        MAX(equipment_matches) AS equipment_matches, MAX(service_matches) AS service_matches
    FROM filtered GROUP BY GROUPING SETS ((TJ_CCUSTO), (TJ_TIPO), (TJ_FILIAL, TJ_SERVICO, service_name))
    HAVING GROUPING(TJ_CCUSTO) = 1 OR NULLIF(LTRIM(RTRIM(TJ_CCUSTO)), '') IS NOT NULL
), ranked AS (
    SELECT grouped.*, ROW_NUMBER() OVER (PARTITION BY dimension ORDER BY quantity DESC, TJ_FILIAL, TJ_CCUSTO, TJ_TIPO, TJ_SERVICO) AS position
    FROM grouped
)
SELECT dimension, TJ_FILIAL, TJ_CCUSTO, TJ_TIPO, TJ_SERVICO, service_name,
    quantity, identity_count, equipment_matches, service_matches
FROM ranked WHERE dimension = 'maintenance' OR position <= 10
ORDER BY dimension, position
OPTION (RECOMPILE)
SQL;
    }

    private const AGE = <<<'SQL'

, aged AS (
    SELECT filtered.*, DATEDIFF(day, origin_date, CONVERT(date, :as_of, 23)) AS age_days
    FROM filtered
), bucketed AS (
    SELECT aged.*, CASE WHEN age_days IS NULL THEN 'unknown' WHEN age_days < 0 THEN 'future'
        WHEN age_days <= 7 THEN '0_7' WHEN age_days <= 15 THEN '8_15'
        WHEN age_days <= 30 THEN '16_30' WHEN age_days <= 60 THEN '31_60'
        ELSE 'over_60' END AS age_bucket FROM aged
)
SQL;

    /** Same sector/master/manual-filter scope, exclusively L/N, with no planned-date cutoff. */
    private static function backlogBase(bool $area): string
    {
        $base = self::base($area, ProtheusOperationalEligibility::OPEN);
        // Route assets belong to Factory even when their legacy cost center maps elsewhere.
        $base = str_replace(ProtheusUnit::predicate('n.TJ_CCUSTO', 'f.unit'),
            RouteChecklist::unitPredicate('n.original_area'), $base);
        return $base . self::AGE . ', classified AS (SELECT bucketed.*, CASE WHEN '
            . RouteChecklist::predicate('TJ_CODBEM', 'original_area') . ' THEN 1 ELSE 0 END AS is_checklist, '
            . RouteChecklist::ageCase() . ' AS checklist_bucket FROM bucketed)';
    }

    public static function backlog(bool $area = true): string
    {
        return self::backlogBase($area) . <<<'SQL'

, grouped AS (
    SELECT 'age' AS dimension,
        age_bucket, NULL AS TJ_FILIAL, NULL AS TJ_TIPO, NULL AS TJ_CODBEM,
        NULL AS equipment_name, NULL AS TJ_CCUSTO,
        COUNT_BIG(*) AS quantity, MAX(identity_count) AS identity_count,
        MAX(equipment_matches) AS equipment_matches, MAX(service_matches) AS service_matches
    FROM classified WHERE is_checklist = 0
    GROUP BY age_bucket
    UNION ALL
    -- A scalar aggregate always emits one total row, including an empty backlog.
    SELECT 'total', NULL, NULL, NULL, NULL, NULL, NULL,
        COUNT_BIG(*) AS quantity, MAX(identity_count) AS identity_count,
        MAX(equipment_matches) AS equipment_matches, MAX(service_matches) AS service_matches
    FROM classified WHERE is_checklist = 0
    UNION ALL
    SELECT 'checklist_age', checklist_bucket, NULL, NULL, NULL, NULL, NULL,
        COUNT_BIG(*), MAX(identity_count), MAX(equipment_matches), MAX(service_matches)
    FROM classified WHERE is_checklist = 1 GROUP BY checklist_bucket
    UNION ALL
    SELECT 'checklist_total', NULL, NULL, NULL, NULL, NULL, NULL,
        COUNT_BIG(*), MAX(identity_count), MAX(equipment_matches), MAX(service_matches)
    FROM classified WHERE is_checklist = 1
), ranked AS (
    SELECT g.*, ROW_NUMBER() OVER (PARTITION BY dimension ORDER BY quantity DESC,
        age_bucket, TJ_FILIAL, TJ_TIPO, TJ_CODBEM, TJ_CCUSTO) AS position FROM grouped g
)
SELECT dimension, age_bucket, TJ_FILIAL, TJ_TIPO, TJ_CODBEM, equipment_name, TJ_CCUSTO,
    quantity, identity_count, equipment_matches, service_matches
FROM ranked WHERE dimension IN ('total', 'age', 'checklist_total', 'checklist_age')
ORDER BY dimension, position
OPTION (RECOMPILE)
SQL;
    }

    public static function page(bool $backlog = false, bool $area = true, bool $costCenterName = false): string
    {
        $source = $backlog ? 'classified' : 'filtered';
        $creationDate = ProtheusQueries::creationDate('filtered.created_at');
        $ageColumns = $backlog ? ', CONVERT(VARCHAR(10), origin_date, 23) AS origin_date, age_days' : '';
        $ageFilter = $backlog ? " AND (CASE WHEN is_checklist = 1 THEN 'route_all' ELSE 'all' END = :backlog_age"
            . " OR CASE WHEN is_checklist = 1 THEN checklist_bucket ELSE age_bucket END = :backlog_bucket)" : '';

        $costCenterColumn = $costCenterName
            ? ", COALESCE(cost_center.name, NULLIF(LTRIM(RTRIM(filtered.TJ_CCUSTO)), '')) AS cost_center_name"
            : '';
        $costCenterJoin = $costCenterName ? <<<'SQL'

OUTER APPLY (
    SELECT MAX(NULLIF(LTRIM(RTRIM(c.CTT_DESC01)), '')) AS name
    FROM dbo.CTT010 c
    WHERE c.CTT_FILIAL = filtered.TJ_FILIAL AND c.CTT_CUSTO = filtered.TJ_CCUSTO
      AND c.D_E_L_E_T_ <> '*'
) cost_center
SQL : '';

        return ($backlog ? self::backlogBase($area) : self::base($area)) . <<<SQL

SELECT record_id, TJ_FILIAL, TJ_ORDEM, descricao, TJ_CODBEM, equipment_name, equipment_family, TJ_SERVICO, service_name,
    TJ_CODAREA, TJ_CCUSTO, TJ_TIPO, TJ_SITUACA, TJ_TERMINO, filtered.status AS status,
    {$creationDate} AS creation_date, CONVERT(VARCHAR(10), origin_date, 23) AS origin_date, CONVERT(VARCHAR(8), origin_date, 112) AS TJ_DTORIGI,
    CONVERT(VARCHAR(10), planned_date, 23) AS planned_date, TJ_HOMPINI, TJ_DTPRINI, TJ_HOPRINI,
    TJ_DTMRINI, TJ_HOMRINI, TJ_DTMRFIM, TJ_HOMRFIM,
    identity_count, equipment_matches, service_matches {$ageColumns}{$costCenterColumn}
FROM {$source} filtered
{$costCenterJoin}
CROSS JOIN (SELECT CAST(:date_start AS VARCHAR(10)) AS start_date, CAST(:date_end AS VARCHAR(10)) AS end_date) d
CROSS JOIN (SELECT CAST(:card_status AS VARCHAR(20)) AS status, CAST(:card_type AS VARCHAR(100)) AS type,
    CAST(:card_service1 AS VARCHAR(100)) AS service1, CAST(:card_service2 AS VARCHAR(100)) AS service2,
    CAST(:card_season AS VARCHAR(20)) AS season) card
WHERE (d.start_date = '' OR indicator_date >= CONVERT(date, NULLIF(d.start_date, ''), 23))
    AND (d.end_date = '' OR indicator_date <= CONVERT(date, NULLIF(d.end_date, ''), 23))
    AND (card.status = '' OR filtered.status = card.status)
    AND (card.type = '' OR TJ_TIPO = card.type)
    AND (card.service1 = '' OR TJ_SERVICO IN (card.service1, card.service2))
    AND (card.season = '' OR EXISTS (
        SELECT 1 FROM OPENJSON(:season_services) WITH (branch VARCHAR(100) '$.branch',
            code VARCHAR(100) '$.code', name VARCHAR(255) '$.name') allowed
        WHERE allowed.branch = filtered.TJ_FILIAL AND allowed.code = filtered.TJ_SERVICO
            AND allowed.name = filtered.service_name
    ))
{$ageFilter}
ORDER BY CASE WHEN :sort_by_creation = 1 THEN filtered.created_at ELSE CAST(filtered.planned_date AS datetime2) END DESC, record_id DESC
OFFSET :offset ROWS FETCH NEXT :fetch ROWS ONLY
OPTION (RECOMPILE)
SQL;
    }

    /** One bounded row per STL010 entry, with order/master data resolved in the same read. */
    public static function entriesPage(bool $backlog = false, bool $area = true): string
    {
        $source = $backlog ? 'classified' : 'filtered';
        $ageFilter = $backlog ? " AND (CASE WHEN is_checklist = 1 THEN 'route_all' ELSE 'all' END = :backlog_age"
            . " OR CASE WHEN is_checklist = 1 THEN checklist_bucket ELSE age_bucket END = :backlog_bucket)" : '';

        return ($backlog ? self::backlogBase($area) : self::base($area)) . <<<SQL

SELECT filtered.record_id, filtered.TJ_FILIAL, filtered.TJ_ORDEM, filtered.descricao,
    filtered.TJ_CODBEM, filtered.equipment_name, filtered.equipment_family, filtered.TJ_SERVICO, filtered.service_name,
    filtered.TJ_CODAREA, filtered.TJ_CCUSTO, cost_center.name AS cost_center_name,
    filtered.TJ_TIPO, filtered.status,
    l.TL_TIPOREG, l.TL_CODIGO, l.TL_DTINICI, l.TL_DTFIM, l.TL_HOINICI, l.TL_HOFIM,
    l.TL_QUANTID, l.TL_UNIDADE,
    CASE WHEN l.TL_TIPOREG = 'M' THEN professional.name END AS professional_name,
    CASE WHEN l.TL_TIPOREG = 'P' THEN product.name END AS product_name,
    cost_center.matches AS cost_center_matches,
    professional.matches AS professional_matches, product.matches AS product_matches,
    filtered.identity_count, filtered.equipment_matches, filtered.service_matches
FROM {$source} filtered
INNER JOIN dbo.STL010 l ON l.TL_ORDEM = filtered.TJ_ORDEM
    AND l.TL_FILIAL = filtered.TJ_FILIAL AND l.D_E_L_E_T_ <> '*'
OUTER APPLY (SELECT COUNT(*) AS matches, MAX(c.CTT_DESC01) AS name FROM dbo.CTT010 c
    WHERE c.CTT_CUSTO = filtered.TJ_CCUSTO AND c.CTT_FILIAL = filtered.TJ_FILIAL
      AND c.D_E_L_E_T_ <> '*') cost_center
OUTER APPLY (SELECT COUNT(*) AS matches, MAX(p.T1_NOME) AS name FROM dbo.ST1010 p
    WHERE l.TL_TIPOREG = 'M' AND p.T1_CODFUNC = l.TL_CODIGO
      AND p.T1_FILIAL = filtered.TJ_FILIAL AND p.D_E_L_E_T_ <> '*') professional
OUTER APPLY (SELECT COUNT(*) AS matches, MAX(p.B1_DESC) AS name FROM dbo.SB1010 p
    WHERE l.TL_TIPOREG = 'P' AND p.B1_COD = l.TL_CODIGO
      AND p.B1_FILIAL = filtered.TJ_FILIAL AND p.D_E_L_E_T_ <> '*') product
CROSS JOIN (SELECT CAST(:date_start AS VARCHAR(10)) AS start_date,
    CAST(:date_end AS VARCHAR(10)) AS end_date) d
CROSS JOIN (SELECT CAST(:card_status AS VARCHAR(20)) AS status, CAST(:card_type AS VARCHAR(100)) AS type,
    CAST(:card_service1 AS VARCHAR(100)) AS service1, CAST(:card_service2 AS VARCHAR(100)) AS service2,
    CAST(:card_season AS VARCHAR(20)) AS season, CAST(:entry_type AS VARCHAR(10)) AS entry_type,
    CAST(:professional AS VARCHAR(100)) AS professional) choice
WHERE (d.start_date = '' OR indicator_date >= CONVERT(date, NULLIF(d.start_date, ''), 23))
    AND (d.end_date = '' OR indicator_date <= CONVERT(date, NULLIF(d.end_date, ''), 23))
    AND (choice.status = '' OR filtered.status = choice.status)
    AND (choice.type = '' OR filtered.TJ_TIPO = choice.type)
    AND (choice.service1 = '' OR filtered.TJ_SERVICO IN (choice.service1, choice.service2))
    AND (choice.season = '' OR EXISTS (
        SELECT 1 FROM OPENJSON(:season_services) WITH (branch VARCHAR(100) '$.branch',
            code VARCHAR(100) '$.code', name VARCHAR(255) '$.name') allowed
        WHERE allowed.branch = filtered.TJ_FILIAL AND allowed.code = filtered.TJ_SERVICO
            AND allowed.name = filtered.service_name))
    AND (choice.entry_type = '' OR l.TL_TIPOREG = choice.entry_type)
    AND (choice.professional = '' OR (l.TL_TIPOREG = 'M' AND l.TL_CODIGO = choice.professional))
{$ageFilter}
ORDER BY planned_date DESC, filtered.record_id DESC, l.R_E_C_N_O_ ASC
OFFSET :offset ROWS FETCH NEXT :fetch ROWS ONLY
OPTION (RECOMPILE)
SQL;
    }
}
