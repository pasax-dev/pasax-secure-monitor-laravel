<?php

namespace Pasax\SecureMonitor\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Pasax\SecureMonitor\Models\PasaxBlockedIp;
use Pasax\SecureMonitor\Models\PasaxLog;
use Throwable;
use ZipArchive;

/**
 * Rekap pemblokiran dikelompokkan per IP, lengkap dengan jejak request
 * yang terjadi sampai sanksi dijatuhkan.
 */
class PasaxBlockedIpReportService
{
    public const MAX_BLOCKS = 20000;

    public const MAX_IPS = 3000;

    public const UI_TIMELINE_LIMIT = 40;

    public const EXPORT_TIMELINE_LIMIT = 200;

    public const MAX_EXPORT_EVENTS = 100000;

    /** @var list<string> */
    public const SOFT_EVENT_TYPES = [
        'login_failed',
        'login_lockout',
        'login_throttle',
        'rate_limit',
        'rate_limited',
    ];

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     groups: list<array<string, mixed>>,
     *     stats: array<string, int|bool>,
     *     filters: array<string, mixed>,
     *     truncated: bool
     * }
     */
    public function build(array $filters): array
    {
        $filters = $this->normalizeFilters($filters);
        $blocks = $this->loadBlocks($filters);
        $truncated = $blocks->count() >= self::MAX_BLOCKS;

        $grouped = $this->groupBlocks($blocks);
        if (count($grouped) > self::MAX_IPS) {
            $grouped = array_slice($grouped, 0, self::MAX_IPS, true);
            $truncated = true;
        }

        $this->attachAggregates($grouped, $filters['lookback_hours']);

        $groups = array_values($grouped);

        if (($filters['review'] ?? '') !== '') {
            $groups = array_values(array_filter(
                $groups,
                fn (array $group): bool => ($group['review'] ?? '') === $filters['review'],
            ));
        }

        $this->sortGroups($groups, (string) ($filters['sort'] ?? 'last_blocked'));

        return [
            'groups' => $groups,
            'stats' => $this->summarize($groups, $truncated),
            'filters' => $filters,
            'truncated' => $truncated,
        ];
    }

    /**
     * Muat linimasa request sampai blokir untuk sekumpulan IP di halaman aktif.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return list<array<string, mixed>>
     */
    public function attachTimelines(array $groups, int $lookbackHours, int $limit = self::UI_TIMELINE_LIMIT): array
    {
        if ($groups === []) {
            return [];
        }

        $keyed = [];
        foreach ($groups as $group) {
            $keyed[(string) $group['ip_address']] = $group;
        }

        $ips = array_keys($keyed);
        $logsByIp = $this->logsForIps($ips, $keyed, $lookbackHours);

        foreach ($groups as $index => $group) {
            $ip = (string) $group['ip_address'];
            $timeline = $this->timelineUntilBlock(
                $logsByIp[$ip] ?? [],
                $group,
                $lookbackHours,
                $limit,
            );
            $groups[$index]['timeline'] = $timeline;
            $groups[$index]['timeline_truncated'] = ($group['leading_event_count'] ?? 0) > count($timeline);
        }

        return $groups;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function writeCsv(array $filters, string $dataset): string
    {
        $report = $this->build($filters);
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }

        fwrite($handle, "\xEF\xBB\xBF");

        if ($dataset === 'timeline') {
            $this->writeTimelineCsv($handle, $report);
        } elseif ($dataset === 'blocks') {
            $this->writeBlocksCsv($handle, $report);
        } else {
            $this->writeSummaryCsv($handle, $report);
        }

        rewind($handle);
        $csv = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $csv;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function writeZip(array $filters, string $path): bool
    {
        if (! class_exists(ZipArchive::class)) {
            return false;
        }

        $report = $this->build($filters);
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return false;
        }

        $zip->addFromString('00-catatan.txt', $this->notesText($report));
        $zip->addFromString('01-ringkasan-per-ip.csv', $this->csvFromWriter(
            fn ($handle) => $this->writeSummaryCsv($handle, $report),
        ));
        $zip->addFromString('02-catatan-blokir.csv', $this->csvFromWriter(
            fn ($handle) => $this->writeBlocksCsv($handle, $report),
        ));
        $zip->addFromString('03-linimasa-sampai-blokir.csv', $this->csvFromWriter(
            fn ($handle) => $this->writeTimelineCsv($handle, $report),
        ));
        $zip->close();

        return is_file($path);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function normalizeFilters(array $filters): array
    {
        $perPage = (int) ($filters['per_page'] ?? 10);
        if (! in_array($perPage, [10, 25, 50], true)) {
            $perPage = 10;
        }

        $lookback = (int) ($filters['lookback_hours'] ?? 24);
        if ($lookback < 1) {
            $lookback = 1;
        }
        if ($lookback > 168) {
            $lookback = 168;
        }

        $review = (string) ($filters['review'] ?? '');
        if (! in_array($review, ['', 'perlu_ditinjau', 'kemungkinan_serangan', 'campuran', 'tanpa_jejak'], true)) {
            $review = '';
        }

        $sort = (string) ($filters['sort'] ?? 'last_blocked');
        if (! in_array($sort, ['last_blocked', 'events', 'blocks', 'review'], true)) {
            $sort = 'last_blocked';
        }

        $status = (string) ($filters['status'] ?? '');
        if (! in_array($status, ['', 'active', 'expired', 'permanent'], true)) {
            $status = '';
        }

        return [
            'search' => trim((string) ($filters['search'] ?? '')),
            'status' => $status,
            'date_from' => (string) ($filters['date_from'] ?? ''),
            'date_to' => (string) ($filters['date_to'] ?? ''),
            'review' => $review,
            'lookback_hours' => $lookback,
            'per_page' => $perPage,
            'sort' => $sort,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, mixed>
     */
    protected function loadBlocks(array $filters): Collection
    {
        $query = PasaxBlockedIp::query();
        $search = (string) $filters['search'];

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('ip_address', 'like', "%{$search}%")
                    ->orWhere('device_id', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        if ($filters['status'] === 'active') {
            $query->where('is_active', true)
                ->where(function ($q): void {
                    $q->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now());
                });
        } elseif ($filters['status'] === 'expired') {
            $query->whereNotNull('expires_at')
                ->where('expires_at', '<=', now());
        } elseif ($filters['status'] === 'permanent') {
            $query->whereNull('expires_at')->where('is_active', true);
        }

        if ($filters['date_from'] !== '') {
            try {
                $query->where('created_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
            } catch (Throwable) {
            }
        }

        if ($filters['date_to'] !== '') {
            try {
                $query->where('created_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
            } catch (Throwable) {
            }
        }

        return $query
            ->orderByRaw('COALESCE(blocked_at, created_at) DESC')
            ->orderByDesc('id')
            ->limit(self::MAX_BLOCKS)
            ->get();
    }

    /**
     * @param  Collection<int, PasaxBlockedIp>  $blocks
     * @return array<string, array<string, mixed>>
     */
    protected function groupBlocks(Collection $blocks): array
    {
        $groups = [];

        foreach ($blocks as $block) {
            $ip = (string) $block->ip_address;
            if ($ip === '') {
                continue;
            }

            $blockedAt = $block->blocked_at ?? $block->created_at;
            if (! isset($groups[$ip])) {
                $groups[$ip] = [
                    'ip_address' => $ip,
                    'block_count' => 0,
                    'active_count' => 0,
                    'permanent_count' => 0,
                    'hit_count' => 0,
                    'first_blocked_at' => $blockedAt,
                    'last_blocked_at' => $blockedAt,
                    'sources' => [],
                    'scopes' => [],
                    'reasons' => [],
                    'notes' => [],
                    'device_ids' => [],
                    'local_ips' => [],
                    'block_ids' => [],
                    'blocks' => [],
                    'leading_event_count' => 0,
                    'after_event_count' => 0,
                    'event_types' => [],
                    'threat_levels' => [],
                    'paths' => [],
                    'rules' => [],
                    'evidence_samples' => [],
                    'user_agents' => [],
                    'methods' => [],
                    'max_threat_level' => null,
                    'max_threat_weight' => 0,
                    'review' => 'tanpa_jejak',
                    'review_notes' => [],
                    'timeline' => [],
                    'timeline_truncated' => false,
                ];
            }

            $groups[$ip]['block_count']++;
            $groups[$ip]['hit_count'] += (int) $block->hit_count;
            $groups[$ip]['block_ids'][] = (int) $block->id;
            $groups[$ip]['blocks'][] = [
                'id' => (int) $block->id,
                'device_id' => $block->device_id,
                'local_ip' => $block->local_ip,
                'block_scope' => $block->block_scope,
                'reason' => $block->reason,
                'notes' => $block->notes,
                'source' => $block->source,
                'blocked_at' => $blockedAt,
                'expires_at' => $block->expires_at,
                'is_active' => (bool) $block->is_active,
                'hit_count' => (int) $block->hit_count,
                'last_hit_at' => $block->last_hit_at,
            ];

            if ($block->is_active) {
                $groups[$ip]['active_count']++;
            }
            if ($block->expires_at === null) {
                $groups[$ip]['permanent_count']++;
            }

            $this->pushUnique($groups[$ip]['sources'], (string) $block->source);
            $this->pushUnique($groups[$ip]['scopes'], (string) $block->block_scope);
            $this->pushUnique($groups[$ip]['reasons'], (string) ($block->reason ?? ''));
            $this->pushUnique($groups[$ip]['notes'], (string) ($block->notes ?? ''));
            $this->pushUnique($groups[$ip]['device_ids'], (string) ($block->device_id ?? ''));
            $this->pushUnique($groups[$ip]['local_ips'], (string) ($block->local_ip ?? ''));

            if ($blockedAt && ($groups[$ip]['first_blocked_at'] === null || $blockedAt->lt($groups[$ip]['first_blocked_at']))) {
                $groups[$ip]['first_blocked_at'] = $blockedAt;
            }
            if ($blockedAt && ($groups[$ip]['last_blocked_at'] === null || $blockedAt->gt($groups[$ip]['last_blocked_at']))) {
                $groups[$ip]['last_blocked_at'] = $blockedAt;
            }
        }

        return $groups;
    }

    /**
     * @param  array<string, array<string, mixed>>  $groups
     */
    protected function attachAggregates(array &$groups, int $lookbackHours): void
    {
        $ips = array_keys($groups);
        foreach (array_chunk($ips, 200) as $chunk) {
            $logsByIp = $this->logsForIps($chunk, $groups, $lookbackHours);
            foreach ($chunk as $ip) {
                $this->aggregateLogs($groups[$ip], $logsByIp[$ip] ?? [], $lookbackHours);
                $this->classify($groups[$ip]);
            }
        }
    }

    /**
     * @param  list<string>  $ips
     * @param  array<string, array<string, mixed>>  $groups
     * @return array<string, list<mixed>>
     */
    protected function logsForIps(array $ips, array $groups, int $lookbackHours): array
    {
        if ($ips === []) {
            return [];
        }

        $minStart = null;
        $maxEnd = null;
        foreach ($ips as $ip) {
            $first = $groups[$ip]['first_blocked_at'] ?? null;
            $last = $groups[$ip]['last_blocked_at'] ?? null;
            if ($first instanceof Carbon) {
                $start = $first->copy()->subHours($lookbackHours);
                if ($minStart === null || $start->lt($minStart)) {
                    $minStart = $start;
                }
            }
            if ($last instanceof Carbon && ($maxEnd === null || $last->gt($maxEnd))) {
                $maxEnd = $last;
            }
        }

        $query = PasaxLog::query()->whereIn('ip_address', $ips);
        if ($minStart instanceof Carbon) {
            $query->where('created_at', '>=', $minStart);
        }

        $logs = $query
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $byIp = [];
        foreach ($logs as $log) {
            $byIp[(string) $log->ip_address][] = $log;
        }

        return $byIp;
    }

    /**
     * @param  array<string, mixed>  $group
     * @param  list<PasaxLog>  $logs
     */
    protected function aggregateLogs(array &$group, array $logs, int $lookbackHours): void
    {
        $first = $group['first_blocked_at'] instanceof Carbon ? $group['first_blocked_at'] : null;
        $last = $group['last_blocked_at'] instanceof Carbon ? $group['last_blocked_at'] : null;
        $windowStart = $first?->copy()->subHours($lookbackHours);

        foreach ($logs as $log) {
            $at = $log->created_at;
            if (! $at instanceof Carbon) {
                continue;
            }

            if ($last instanceof Carbon && $at->gt($last)) {
                $group['after_event_count']++;

                continue;
            }

            if ($windowStart instanceof Carbon && $at->lt($windowStart)) {
                continue;
            }

            $group['leading_event_count']++;
            $this->increment($group['event_types'], (string) $log->event_type);
            $this->increment($group['threat_levels'], (string) $log->threat_level);
            $this->increment($group['methods'], (string) ($log->method ?? ''));
            $this->incrementCapped($group['paths'], (string) ($log->path ?? ''), 25);
            $this->incrementCapped($group['rules'], (string) ($log->rule_label ?: $log->event_type), 20);
            $this->pushCapped($group['evidence_samples'], trim((string) ($log->evidence ?? '')), 8);
            $this->pushCapped($group['user_agents'], trim((string) ($log->user_agent ?? '')), 6);

            $weight = PasaxLog::LEVEL_WEIGHTS[$log->threat_level] ?? 0;
            if ($weight > (int) $group['max_threat_weight']) {
                $group['max_threat_weight'] = $weight;
                $group['max_threat_level'] = $log->threat_level;
            }
        }
    }

    /**
     * @param  list<PasaxLog>  $logs
     * @param  array<string, mixed>  $group
     * @return list<array<string, mixed>>
     */
    protected function timelineUntilBlock(array $logs, array $group, int $lookbackHours, int $limit): array
    {
        $first = $group['first_blocked_at'] instanceof Carbon ? $group['first_blocked_at'] : null;
        $last = $group['last_blocked_at'] instanceof Carbon ? $group['last_blocked_at'] : null;
        $windowStart = $first?->copy()->subHours($lookbackHours);
        $rows = [];

        foreach ($logs as $log) {
            $at = $log->created_at;
            if (! $at instanceof Carbon) {
                continue;
            }
            if ($last instanceof Carbon && $at->gt($last)) {
                continue;
            }
            if ($windowStart instanceof Carbon && $at->lt($windowStart)) {
                continue;
            }

            $phase = 'sampai_blokir';
            if ($first instanceof Carbon && $at->lte($first)) {
                $phase = 'sebelum_blokir_pertama';
            } elseif ($last instanceof Carbon && $at->lte($last)) {
                $phase = 'di_antara_blokir';
            }

            $rows[] = [
                'id' => (int) $log->id,
                'created_at' => $at,
                'event_type' => $log->event_type,
                'threat_level' => $log->threat_level,
                'method' => $log->method,
                'path' => $log->path,
                'full_url' => $log->full_url,
                'rule_label' => $log->rule_label,
                'evidence' => $log->evidence,
                'user_agent' => $log->user_agent,
                'referer' => $log->referer,
                'device_id' => $log->device_id,
                'was_blocked' => (bool) $log->was_blocked,
                'action_taken' => $log->action_taken,
                'phase' => $phase,
            ];

            if (count($rows) >= $limit) {
                break;
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $group
     */
    protected function classify(array &$group): void
    {
        $notes = [];
        $eventTypes = array_keys($group['event_types']);
        $attackTypes = $this->attackEventTypes();
        $attackHits = array_values(array_intersect($eventTypes, $attackTypes));
        $softHits = array_values(array_intersect($eventTypes, self::SOFT_EVENT_TYPES));
        $otherHits = array_values(array_diff($eventTypes, $attackHits, $softHits));
        $maxWeight = (int) $group['max_threat_weight'];
        $leading = (int) $group['leading_event_count'];

        if ($leading === 0) {
            $group['review'] = 'tanpa_jejak';
            $notes[] = 'Tidak ada log request pada jendela sebelum pemblokiran. Periksa sumber blokir manual atau log yang sudah terhapus.';
            $group['review_notes'] = $notes;

            return;
        }

        if ($attackHits !== [] && ($softHits !== [] || $otherHits !== [])) {
            $group['review'] = 'campuran';
            $notes[] = 'Ada jejak rule serangan sekaligus aktivitas lain. Pisahkan request pemicu dari lalu lintas yang tampak wajar.';
        } elseif ($attackHits !== [] || $maxWeight >= 3) {
            $group['review'] = 'kemungkinan_serangan';
            $notes[] = 'Jejak sebelum blokir memuat rule serangan atau tingkat high/critical.';
        } else {
            $group['review'] = 'perlu_ditinjau';
            $notes[] = 'Tidak ada rule serangan yang jelas dan tingkat tertinggi hanya low/medium. Cocok ditinjau sebagai kemungkinan false-positive.';
        }

        if ($softHits !== []) {
            $notes[] = 'Termasuk event login/rate yang biasanya tidak memicu auto-block: '.implode(', ', $softHits).'.';
        }

        if ($attackHits !== []) {
            $notes[] = 'Rule serangan yang muncul: '.implode(', ', $attackHits).'.';
        }

        $ordinaryPaths = $this->ordinaryPaths(array_keys($group['paths']));
        if ($ordinaryPaths !== [] && $group['review'] !== 'kemungkinan_serangan') {
            $notes[] = 'Beberapa path terlihat seperti halaman aplikasi biasa: '.implode(', ', array_slice($ordinaryPaths, 0, 5)).'.';
        }

        $group['review_notes'] = $notes;
    }

    /**
     * @return list<string>
     */
    protected function attackEventTypes(): array
    {
        $ids = ['sensitive_path', 'scanner', 'blocked_ip'];

        foreach ((array) config('pasax.rules', []) as $rule) {
            if (is_array($rule) && ! empty($rule['id'])) {
                $ids[] = (string) $rule['id'];
            }
        }

        foreach ((array) config('pasax.instant_block.signatures', []) as $signature) {
            if (is_array($signature) && ! empty($signature['id'])) {
                $ids[] = (string) $signature['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    protected function ordinaryPaths(array $paths): array
    {
        $ordinary = [];
        foreach ($paths as $path) {
            $value = strtolower($path);
            if ($value === '' || $value === '/') {
                $ordinary[] = $path;

                continue;
            }
            if (preg_match('/(\.\.|%2e%2e|\.env|wp-|phpmyadmin|eval\(|union\s+select|<script|%00)/i', $value)) {
                continue;
            }
            if (preg_match('#^/[a-z0-9_\-./]*$#i', $path)) {
                $ordinary[] = $path;
            }
        }

        return array_values(array_unique($ordinary));
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     */
    protected function sortGroups(array &$groups, string $sort): void
    {
        usort($groups, function (array $a, array $b) use ($sort): int {
            return match ($sort) {
                'events' => ($b['leading_event_count'] <=> $a['leading_event_count'])
                    ?: strcmp((string) $a['ip_address'], (string) $b['ip_address']),
                'blocks' => ($b['block_count'] <=> $a['block_count'])
                    ?: strcmp((string) $a['ip_address'], (string) $b['ip_address']),
                'review' => strcmp((string) $a['review'], (string) $b['review'])
                    ?: (($b['leading_event_count'] ?? 0) <=> ($a['leading_event_count'] ?? 0)),
                default => $this->compareBlockedAt($b['last_blocked_at'] ?? null, $a['last_blocked_at'] ?? null)
                    ?: strcmp((string) $a['ip_address'], (string) $b['ip_address']),
            };
        });
    }

    protected function compareBlockedAt(mixed $left, mixed $right): int
    {
        $leftTs = $left instanceof Carbon ? $left->getTimestamp() : 0;
        $rightTs = $right instanceof Carbon ? $right->getTimestamp() : 0;

        return $leftTs <=> $rightTs;
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @return array<string, int|bool>
     */
    protected function summarize(array $groups, bool $truncated): array
    {
        $stats = [
            'unique_ips' => count($groups),
            'blocks' => 0,
            'active' => 0,
            'leading_events' => 0,
            'perlu_ditinjau' => 0,
            'kemungkinan_serangan' => 0,
            'campuran' => 0,
            'tanpa_jejak' => 0,
            'truncated' => $truncated,
        ];

        foreach ($groups as $group) {
            $stats['blocks'] += (int) $group['block_count'];
            $stats['active'] += (int) $group['active_count'];
            $stats['leading_events'] += (int) $group['leading_event_count'];
            $review = (string) $group['review'];
            if (isset($stats[$review])) {
                $stats[$review]++;
            }
        }

        return $stats;
    }

    /**
     * @param  resource  $handle
     * @param  array<string, mixed>  $report
     */
    protected function writeSummaryCsv($handle, array $report): void
    {
        fputcsv($handle, [
            'ip_address',
            'jumlah_blokir',
            'blokir_aktif',
            'blokir_permanen',
            'total_hits',
            'pertama_diblokir',
            'terakhir_diblokir',
            'sumber',
            'lingkup',
            'alasan',
            'catatan_blokir',
            'device_id',
            'local_ip',
            'jumlah_event_sampai_blokir',
            'jumlah_event_setelah_blokir',
            'tingkat_tertinggi',
            'sebaran_tingkat',
            'jenis_event',
            'rule',
            'path',
            'method',
            'contoh_evidence',
            'user_agent',
            'status_tinjauan',
            'catatan_tinjauan',
            'id_blokir',
        ]);

        foreach ($report['groups'] as $group) {
            fputcsv($handle, $this->csvRow([
                $group['ip_address'],
                $group['block_count'],
                $group['active_count'],
                $group['permanent_count'],
                $group['hit_count'],
                $this->stamp($group['first_blocked_at'] ?? null),
                $this->stamp($group['last_blocked_at'] ?? null),
                implode(' | ', $group['sources']),
                implode(' | ', $group['scopes']),
                implode(' | ', $group['reasons']),
                implode(' | ', $group['notes']),
                implode(' | ', $group['device_ids']),
                implode(' | ', $group['local_ips']),
                $group['leading_event_count'],
                $group['after_event_count'],
                $group['max_threat_level'] ?? '',
                $this->flattenCounts($group['threat_levels']),
                $this->flattenCounts($group['event_types']),
                $this->flattenCounts($group['rules']),
                $this->flattenCounts($group['paths']),
                $this->flattenCounts($group['methods']),
                implode(' | ', $group['evidence_samples']),
                implode(' | ', $group['user_agents']),
                $group['review'],
                implode(' ', $group['review_notes']),
                implode(' | ', $group['block_ids']),
            ]));
        }
    }

    /**
     * @param  resource  $handle
     * @param  array<string, mixed>  $report
     */
    protected function writeBlocksCsv($handle, array $report): void
    {
        fputcsv($handle, [
            'ip_address',
            'block_id',
            'device_id',
            'local_ip',
            'block_scope',
            'reason',
            'notes',
            'source',
            'blocked_at',
            'expires_at',
            'is_active',
            'hit_count',
            'last_hit_at',
            'status_tinjauan_ip',
        ]);

        foreach ($report['groups'] as $group) {
            foreach ($group['blocks'] as $block) {
                fputcsv($handle, $this->csvRow([
                    $group['ip_address'],
                    $block['id'],
                    $block['device_id'] ?? '',
                    $block['local_ip'] ?? '',
                    $block['block_scope'] ?? '',
                    $block['reason'] ?? '',
                    $block['notes'] ?? '',
                    $block['source'] ?? '',
                    $this->stamp($block['blocked_at'] ?? null),
                    $this->stamp($block['expires_at'] ?? null) ?: 'permanent',
                    ! empty($block['is_active']) ? '1' : '0',
                    $block['hit_count'] ?? 0,
                    $this->stamp($block['last_hit_at'] ?? null),
                    $group['review'],
                ]));
            }
        }
    }

    /**
     * @param  resource  $handle
     * @param  array<string, mixed>  $report
     */
    protected function writeTimelineCsv($handle, array $report): void
    {
        fputcsv($handle, [
            'ip_address',
            'status_tinjauan_ip',
            'log_id',
            'waktu',
            'fase',
            'event_type',
            'threat_level',
            'method',
            'path',
            'full_url',
            'rule_label',
            'evidence',
            'user_agent',
            'referer',
            'device_id',
            'was_blocked',
            'action_taken',
            'pertama_diblokir',
            'terakhir_diblokir',
            'alasan_blokir',
        ]);

        $written = 0;
        $lookback = (int) ($report['filters']['lookback_hours'] ?? 24);
        $groupsByIp = [];
        foreach ($report['groups'] as $group) {
            $groupsByIp[(string) $group['ip_address']] = $group;
        }

        foreach (array_chunk(array_keys($groupsByIp), 100) as $chunk) {
            $logsByIp = $this->logsForIps($chunk, $groupsByIp, $lookback);
            foreach ($chunk as $ip) {
                $group = $groupsByIp[$ip];
                $timeline = $this->timelineUntilBlock(
                    $logsByIp[$ip] ?? [],
                    $group,
                    $lookback,
                    self::EXPORT_TIMELINE_LIMIT,
                );

                if ($timeline === []) {
                    fputcsv($handle, $this->csvRow([
                        $ip,
                        $group['review'],
                        '',
                        '',
                        'tanpa_log',
                        '',
                        '',
                        '',
                        '',
                        '',
                        '',
                        '',
                        '',
                        '',
                        '',
                        '',
                        '',
                        $this->stamp($group['first_blocked_at'] ?? null),
                        $this->stamp($group['last_blocked_at'] ?? null),
                        implode(' | ', $group['reasons']),
                    ]));
                    $written++;

                    continue;
                }

                foreach ($timeline as $event) {
                    if ($written >= self::MAX_EXPORT_EVENTS) {
                        return;
                    }
                    fputcsv($handle, $this->csvRow([
                        $ip,
                        $group['review'],
                        $event['id'],
                        $this->stamp($event['created_at'] ?? null),
                        $event['phase'],
                        $event['event_type'],
                        $event['threat_level'],
                        $event['method'] ?? '',
                        $event['path'] ?? '',
                        $event['full_url'] ?? '',
                        $event['rule_label'] ?? '',
                        $event['evidence'] ?? '',
                        $event['user_agent'] ?? '',
                        $event['referer'] ?? '',
                        $event['device_id'] ?? '',
                        ! empty($event['was_blocked']) ? '1' : '0',
                        $event['action_taken'] ?? '',
                        $this->stamp($group['first_blocked_at'] ?? null),
                        $this->stamp($group['last_blocked_at'] ?? null),
                        implode(' | ', $group['reasons']),
                    ]));
                    $written++;
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $report
     */
    protected function notesText(array $report): string
    {
        $filters = $report['filters'];
        $stats = $report['stats'];

        return implode("\n", [
            'Pasax — rekap IP terblokir dikelompokkan per alamat',
            'Dibuat: '.now()->toDateTimeString(),
            'Filter pencarian: '.(($filters['search'] ?? '') !== '' ? $filters['search'] : '-'),
            'Filter status: '.(($filters['status'] ?? '') !== '' ? $filters['status'] : 'semua'),
            'Filter tinjauan: '.(($filters['review'] ?? '') !== '' ? $filters['review'] : 'semua'),
            'Jendela log sebelum blokir pertama: '.($filters['lookback_hours'] ?? 24).' jam',
            '',
            'Isi berkas:',
            '- 01-ringkasan-per-ip.csv : satu baris per IP, agregat blokir + jejak request sampai diblokir',
            '- 02-catatan-blokir.csv : setiap catatan blokir (satu IP bisa punya beberapa sanksi)',
            '- 03-linimasa-sampai-blokir.csv : urutan request/log sampai IP tersebut diblokir',
            '',
            'Status tinjauan:',
            '- perlu_ditinjau : tidak ada rule serangan jelas; kandidat aktivitas yang dianggap wajar',
            '- kemungkinan_serangan : ada rule serangan atau tingkat high/critical',
            '- campuran : ada jejak serangan sekaligus aktivitas lain',
            '- tanpa_jejak : tidak ada log pada jendela sebelum blokir',
            '',
            'Ringkasan saat ini:',
            'IP unik: '.($stats['unique_ips'] ?? 0),
            'Catatan blokir: '.($stats['blocks'] ?? 0),
            'Perlu ditinjau: '.($stats['perlu_ditinjau'] ?? 0),
            'Kemungkinan serangan: '.($stats['kemungkinan_serangan'] ?? 0),
            'Campuran: '.($stats['campuran'] ?? 0),
            'Tanpa jejak: '.($stats['tanpa_jejak'] ?? 0),
            ! empty($stats['truncated']) ? 'Peringatan: data dipotong karena melebihi batas laporan.' : 'Data lengkap sesuai filter.',
            '',
            'Label tinjauan membantu analisis, bukan keputusan buka blokir otomatis.',
        ])."\n";
    }

    /**
     * @param  callable(resource): void  $writer
     */
    protected function csvFromWriter(callable $writer): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }
        fwrite($handle, "\xEF\xBB\xBF");
        $writer($handle);
        rewind($handle);
        $csv = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $csv;
    }

    /**
     * @param  list<mixed>  $row
     * @return list<string>
     */
    protected function csvRow(array $row): array
    {
        return array_map(function ($value): string {
            $text = is_scalar($value) || $value === null ? (string) $value : json_encode($value);
            $text = str_replace(["\r\n", "\r"], "\n", $text);
            if ($text !== '' && preg_match('/^[=+\-@\t]/', $text)) {
                return "'".$text;
            }

            return $text;
        }, $row);
    }

    /**
     * @param  array<string, int>  $counts
     */
    protected function flattenCounts(array $counts): string
    {
        arsort($counts);
        $parts = [];
        foreach ($counts as $key => $count) {
            if ($key === '') {
                continue;
            }
            $parts[] = $key.' ('.$count.')';
        }

        return implode(' | ', $parts);
    }

    protected function stamp(mixed $value): string
    {
        if ($value instanceof Carbon) {
            return $value->format('Y-m-d H:i:s');
        }

        return $value ? (string) $value : '';
    }

    /**
     * @param  list<string>  $list
     */
    protected function pushUnique(array &$list, string $value): void
    {
        $value = trim($value);
        if ($value === '' || in_array($value, $list, true)) {
            return;
        }
        $list[] = $value;
    }

    /**
     * @param  array<string, int>  $counts
     */
    protected function increment(array &$counts, string $key): void
    {
        $key = trim($key);
        if ($key === '') {
            return;
        }
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }

    /**
     * @param  array<string, int>  $counts
     */
    protected function incrementCapped(array &$counts, string $key, int $maxKeys): void
    {
        $key = trim($key);
        if ($key === '') {
            return;
        }
        if (! isset($counts[$key]) && count($counts) >= $maxKeys) {
            return;
        }
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }

    /**
     * @param  list<string>  $list
     */
    protected function pushCapped(array &$list, string $value, int $max): void
    {
        if ($value === '' || in_array($value, $list, true) || count($list) >= $max) {
            return;
        }
        $list[] = $value;
    }
}
