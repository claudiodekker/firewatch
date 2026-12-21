<?php

namespace ClaudioDekker\Firewatch\Mcp\Detectors;

use ClaudioDekker\Firewatch\ExecutionType;
use ClaudioDekker\Firewatch\Mcp\CompiledView;
use ClaudioDekker\Firewatch\Mcp\Percentile;
use ClaudioDekker\Firewatch\Mcp\Refusal;
use ClaudioDekker\Firewatch\Mcp\Stored;
use ClaudioDekker\Firewatch\Mcp\Window;
use ClaudioDekker\Firewatch\RecordType;
use ClaudioDekker\Firewatch\Store\Cell;
use ClaudioDekker\Firewatch\Store\Markers;
use SQLite3;

/**
 * @internal
 */
class NPlusOne implements Detector
{
    /**
     * The most call sites a finding lists.
     */
    protected const CALL_SITES = 3;

    /**
     * The characters a read's SQL may begin with before its first keyword.
     */
    protected const LEADING_WHITESPACE = 'char(32, 9, 10, 13)';

    /**
     * Get the name of the shape the detector judges.
     */
    public function name(): DetectorName
    {
        return DetectorName::N_PLUS_ONE;
    }

    /**
     * Get the threshold the detector takes.
     */
    public function threshold(): Threshold
    {
        return new Threshold(name: 'runs', unit: 'runs', default: 3, minimum: 2);
    }

    /**
     * Get the record types the detector examines.
     *
     * @return list<RecordType>
     */
    public function types(): array
    {
        return [RecordType::QUERY, ...ExecutionType::records()];
    }

    /**
     * Get what the detector judges: each execution by the queries it repeated.
     */
    public function judges(): Subject
    {
        return Subject::EXECUTIONS;
    }

    /**
     * Judge the executions that started in the window.
     */
    public function judge(SQLite3 $connection, Markers $meta, Window $window, int|float $threshold, ?string $group, int $limit): Judgement
    {
        $this->refuseQueryGroup($connection, $group);

        $examination = Examination::queried($connection, $meta, $window, $group, ExecutionType::records());
        $caveats = [__('firewatch::messages.detect_caveat_reads'), ...$examination->caveats()];
        $described = $this->threshold()->describe($threshold);

        if ($examination->examined === 0) {
            return Judgement::notEvaluated($this->name(), $described, Reason::NO_RECORDS, caveats: $caveats);
        }

        $groups = $this->groups($connection, $window, $examination->executions, $threshold);

        if ($groups === []) {
            return Judgement::of($this->name(), $described, examined: $examination->examined, total: 0, findings: [], caveats: $caveats);
        }

        $shown = Judgement::worst($groups, fn (array $a, array $b) => $this->worse($a, $b, $threshold), $limit);
        $findings = array_map(fn (array $row) => $this->finding($row, $threshold), $shown);

        return Judgement::of($this->name(), $described, examined: $examination->examined, total: count($groups), findings: $findings, caveats: $caveats);
    }

    /**
     * Refuse the hash of a query group.
     */
    protected function refuseQueryGroup(SQLite3 $connection, ?string $group): void
    {
        if ($group === null || Stored::rows($connection, 'SELECT 1 FROM queries WHERE group_hash = :group LIMIT 1', ['group' => $group]) === []) {
            return;
        }

        throw Refusal::invalid(
            argument: 'group',
            expected: 'the group id of a route, command, job or scheduled task',
            value: json_encode($group, JSON_THROW_ON_ERROR),
            accepted: 'the group id of an execution; a query group is a different question: rank the queries with `rank`',
            example: 'detect(shape: "n-plus-one", group: "<group id of an execution>")',
        );
    }

    /**
     * Compare two groups, a loop first and an unknown pattern last, then the one with more runs and then more time.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    protected function worse(array $a, array $b, int|float $threshold): int
    {
        $worst = fn (array $row) => [$row['worst_runs'], $row['total_micros']];

        return [
            RunPattern::of($a['application'], $a['vendor'], $threshold)->precedence(),
            ...$worst($b),
            $a['eg'],
            $a['qg'],
        ] <=> [
            RunPattern::of($b['application'], $b['vendor'], $threshold)->precedence(),
            ...$worst($a),
            $b['eg'],
            $b['qg'],
        ];
    }

    /**
     * Get the qualifying execution and query group pairs, with their worst and latest executions, call sites, sample query and run pattern counts.
     *
     * @return list<array<string, mixed>>
     */
    protected function groups(SQLite3 $connection, Window $window, Fragment $executions, int|float $runs): array
    {
        $trimmed = 'lower(ltrim(queries.sql, '.self::LEADING_WHITESPACE.'))';
        $file = "replace(coalesce(file, ''), char(92), '/')";
        $reach = Fragment::reach();
        $callSites = self::CALL_SITES;

        return Stored::rows($connection, "{$executions->sql}, runs AS (
            SELECT executions.execution_id, executions.group_hash AS eg, queries.group_hash AS qg, executions.id, executions.started_at, executions.user_id,
                executions.duration, executions.type, executions.source, executions.label, count(*) AS runs, total(queries.duration) AS micros
            FROM executions JOIN queries ON queries.execution_id = executions.execution_id
            WHERE ({$trimmed} LIKE 'select%' OR {$trimmed} LIKE 'with%')
            GROUP BY executions.execution_id, queries.group_hash HAVING count(*) >= :runs
        ), ranked AS MATERIALIZED (
            SELECT *, ROW_NUMBER() OVER (PARTITION BY eg, qg ORDER BY runs DESC, micros DESC, started_at DESC, id DESC) AS worst_position,
                ROW_NUMBER() OVER (PARTITION BY eg, qg ORDER BY started_at DESC, id DESC) AS latest_position
            FROM runs
        ), groups AS MATERIALIZED (
            SELECT eg, qg, max(runs) AS worst_runs, count(*) AS affected, sum(runs) AS total_runs, total(micros) AS total_micros,
                {$reach},
                max(CASE WHEN worst_position = 1 THEN execution_id END) AS worst_execution_id,
                max(CASE WHEN worst_position = 1 THEN micros END) AS worst_micros,
                max(CASE WHEN worst_position = 1 THEN duration END) AS worst_duration,
                max(CASE WHEN worst_position = 1 THEN type END) AS worst_type,
                max(CASE WHEN worst_position = 1 THEN source END) AS worst_source,
                max(CASE WHEN worst_position = 1 THEN label END) AS worst_label,
                max(CASE WHEN latest_position = 1 THEN execution_id END) AS latest_execution_id
            FROM ranked GROUP BY eg, qg
        ), matched_queries AS MATERIALIZED (
            SELECT ranked.eg, ranked.qg, ranked.execution_id, ranked.worst_position, queries.file, queries.line, queries.bindings, queries.sql
            FROM ranked CROSS JOIN queries ON queries.execution_id = ranked.execution_id AND queries.group_hash IS ranked.qg
            WHERE ({$trimmed} LIKE 'select%' OR {$trimmed} LIKE 'with%')
        ), sites AS MATERIALIZED (
            SELECT eg, qg, file, line, runs, position FROM (
                SELECT eg, qg, file, line, count(*) AS runs,
                    ROW_NUMBER() OVER (PARTITION BY eg, qg ORDER BY count(*) DESC, file, line) AS position
                FROM matched_queries
                GROUP BY eg, qg, file, line
            ) WHERE position <= {$callSites}
        ), sample_queries AS MATERIALIZED (
            SELECT eg, qg, count(DISTINCT bindings) AS distinct_bindings, count(*) FILTER (WHERE bindings IS NULL) AS unpaired, min(sql) AS sql
            FROM matched_queries
            WHERE worst_position = 1
            GROUP BY eg, qg
        ), patterns AS MATERIALIZED (
            SELECT eg, qg, coalesce(max(runs) FILTER (WHERE application), 0) AS application, coalesce(max(runs) FILTER (WHERE NOT application), 0) AS vendor FROM (
                SELECT eg, qg, count(*) AS runs, ({$file} <> '' AND {$file} NOT LIKE 'vendor/%' AND {$file} NOT LIKE '%/vendor/%') AS application
                FROM matched_queries
                GROUP BY execution_id, qg, file, line
            ) GROUP BY eg, qg
        )
        SELECT groups.eg, groups.qg, groups.worst_runs, groups.affected, groups.total_runs, groups.total_micros,
            groups.first_seen, groups.last_seen, groups.actors, groups.anonymous,
            groups.worst_execution_id, groups.worst_micros, groups.worst_duration, groups.worst_type, groups.worst_source, groups.worst_label,
            groups.latest_execution_id,
            sample_queries.distinct_bindings, sample_queries.unpaired, sample_queries.sql,
            patterns.application, patterns.vendor,
            (SELECT json_group_array(json_object('file', file, 'line', line, 'runs', runs)) FROM (
                SELECT file, line, runs FROM sites WHERE sites.eg IS groups.eg AND sites.qg IS groups.qg ORDER BY position
            )) AS call_sites
        FROM groups
        JOIN sample_queries ON sample_queries.eg IS groups.eg AND sample_queries.qg IS groups.qg
        JOIN patterns ON patterns.eg IS groups.eg AND patterns.qg IS groups.qg", [
            ...$executions->bindings,
            'runs' => $runs,
        ], $window);
    }

    /**
     * Get the finding of one execution group and query group.
     *
     * @param  array<string, mixed>  $row
     */
    protected function finding(array $row, int|float $threshold): Finding
    {
        $label = RecordType::from($row['worst_type'])->groupLabel($row['worst_label']);
        $share = is_numeric($row['worst_duration']) ? Percentile::percent($row['worst_micros'], $row['worst_duration']) : null;
        $pattern = RunPattern::of($row['application'], $row['vendor'], $threshold);
        $sites = array_map(fn (array $site) => [
            'file' => $site['file'],
            'line' => $site['line'],
            ...CompiledView::of($site['file']),
            'runs' => $site['runs'],
        ], Cell::json($row['call_sites']));

        $reached = [
            ...$row,
            'group_hash' => $row['eg'],
        ];

        return Finding::from(
            $reached,
            name: "{$label}: {$row['sql']}",
            count: $row['worst_runs'],
            evidence: [
                'worst_runs' => $row['worst_runs'],
                'executions_affected' => $row['affected'],
                'total_runs' => $row['total_runs'],
                'total_ms' => Stored::milliseconds($row['total_micros']),
                'worst_share_pct' => $share,
                'distinct_bindings' => $row['unpaired'] > 0 ? null : $row['distinct_bindings'],
                'pattern' => $pattern->value,
                'unit' => [
                    'source' => $row['worst_source'],
                    'label' => $label,
                ],
                'call_sites' => $sites,
            ],
            worstExecutionId: $row['worst_execution_id'],
        );
    }
}
