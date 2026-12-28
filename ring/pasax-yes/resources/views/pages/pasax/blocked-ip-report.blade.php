@extends('pages.pasax.layout', ['heading' => __('Rekap blokir per IP'), 'subheading' => __('Jejak request sampai IP diblokir, dikelompokkan untuk analisis')])

@section('page_support_key', 'blocked-ip-report')

@section('content')
@php
    $DV = \Pasax\SecureMonitor\Support\DashboardView::class;
    $exportQuery = array_filter([
        'search' => $filters['search'] ?? '',
        'status' => $filters['status'] ?? '',
        'date_from' => $filters['date_from'] ?? '',
        'date_to' => $filters['date_to'] ?? '',
        'review' => $filters['review'] ?? '',
        'lookback_hours' => $filters['lookback_hours'] ?? 24,
        'sort' => $filters['sort'] ?? 'last_blocked',
    ], fn ($value) => $value !== '' && $value !== null);
    $reviewLabels = [
        'perlu_ditinjau' => __('Perlu ditinjau'),
        'kemungkinan_serangan' => __('Kemungkinan serangan'),
        'campuran' => __('Campuran'),
        'tanpa_jejak' => __('Tanpa jejak log'),
    ];
    $reviewBadges = [
        'perlu_ditinjau' => 'sec-badge-medium',
        'kemungkinan_serangan' => 'sec-badge-critical',
        'campuran' => 'sec-badge-high',
        'tanpa_jejak' => 'sec-badge-low',
    ];
@endphp

<style>
    .sec-report-note { color: var(--sec-text-muted); font-size: 13px; line-height: 1.55; margin: 0; }
    .sec-report-actions { display: flex; flex-wrap: wrap; gap: 8px; }
    .sec-report-group { margin-top: 16px; }
    .sec-report-meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px 16px; margin-bottom: 12px; }
    .sec-report-k { font-size: 11px; color: var(--sec-text-muted); text-transform: uppercase; letter-spacing: .04em; }
    .sec-report-v { font-size: 13px; margin-top: 2px; word-break: break-word; }
    .sec-table-wrap[tabindex="0"]:focus { outline: 2px solid var(--sec-accent, #38bdf8); outline-offset: 2px; }
    .sec-caption { caption-side: top; text-align: left; font-weight: 600; padding: 0 0 10px; }
    .sec-chip-row { display: flex; flex-wrap: wrap; gap: 6px; }
    .sec-review-notes { margin: 8px 0 0; padding-left: 18px; color: var(--sec-text-muted); font-size: 13px; }
    @media (max-width: 720px) {
        .sec-report-actions { width: 100%; }
    }
</style>

<a href="{{ $urls['index'] }}" class="sec-back-link">← {{ __('Kembali ke daftar blokir') }}</a>

<div class="sec-card">
    <h2 class="sec-card-title" style="margin-bottom: 8px;">{{ __('Mengapa rekap ini dibuat') }}</h2>
    <p class="sec-report-note">
        {{ __('Setiap IP dirangkum sekali. Linimasa di bawah menunjukkan request yang tercatat sampai sanksi dijatuhkan, supaya bisa dicek apakah pemblokiran berasal dari serangan sungguhan atau aktivitas yang sebenarnya wajar.') }}
    </p>
    @if (! empty($truncated))
        <p class="sec-report-note" style="margin-top: 8px; color: var(--sec-danger);">
            {{ __('Laporan dipotong karena jumlah catatan melebihi batas aman. Persempit filter tanggal atau pencarian.') }}
        </p>
    @endif
</div>

<div class="sec-grid-4">
    <div class="sec-stat-card">
        <div class="sec-stat-label">{{ __('IP unik') }}</div>
        <div class="sec-stat-value">{{ number_format($stats['unique_ips'] ?? 0) }}</div>
    </div>
    <div class="sec-stat-card">
        <div class="sec-stat-label">{{ __('Perlu ditinjau') }}</div>
        <div class="sec-stat-value">{{ number_format($stats['perlu_ditinjau'] ?? 0) }}</div>
    </div>
    <div class="sec-stat-card">
        <div class="sec-stat-label">{{ __('Kemungkinan serangan') }}</div>
        <div class="sec-stat-value sec-text-danger">{{ number_format($stats['kemungkinan_serangan'] ?? 0) }}</div>
    </div>
    <div class="sec-stat-card">
        <div class="sec-stat-label">{{ __('Event sampai blokir') }}</div>
        <div class="sec-stat-value">{{ number_format($stats['leading_events'] ?? 0) }}</div>
    </div>
</div>

<div class="sec-card">
    <form method="GET" action="{{ $urls['report'] }}" class="sec-toolbar" style="margin-bottom: 0;">
        <div class="sec-toolbar-group" style="flex: 1;">
            <div>
                <label class="sec-label" for="report_search">{{ __('Cari') }}</label>
                <input id="report_search" type="text" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="{{ __('Search IP, device, reason...') }}" class="sec-input" style="min-width: 200px;">
            </div>
            <div>
                <label class="sec-label" for="report_status">{{ __('Status blokir') }}</label>
                <select id="report_status" name="status" class="sec-select">
                    @foreach (['' => __('All'), 'active' => __('Active'), 'expired' => __('Expired'), 'permanent' => __('Permanent')] as $val => $label)
                        <option value="{{ $val }}" @selected(($filters['status'] ?? '') === $val)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="sec-label" for="report_review">{{ __('Hasil tinjauan') }}</label>
                <select id="report_review" name="review" class="sec-select">
                    <option value="">{{ __('Semua') }}</option>
                    @foreach ($reviewLabels as $val => $label)
                        <option value="{{ $val }}" @selected(($filters['review'] ?? '') === $val)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="sec-label" for="report_lookback">{{ __('Jendela log (jam)') }}</label>
                <input id="report_lookback" type="number" min="1" max="168" name="lookback_hours" value="{{ $filters['lookback_hours'] ?? 24 }}" class="sec-input" style="width: 110px;">
            </div>
            <div>
                <label class="sec-label" for="report_date_from">{{ __('From') }}</label>
                <input id="report_date_from" type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}" class="sec-input">
            </div>
            <div>
                <label class="sec-label" for="report_date_to">{{ __('To') }}</label>
                <input id="report_date_to" type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}" class="sec-input">
            </div>
            <div>
                <label class="sec-label" for="report_sort">{{ __('Urutkan') }}</label>
                <select id="report_sort" name="sort" class="sec-select">
                    <option value="last_blocked" @selected(($filters['sort'] ?? '') === 'last_blocked')>{{ __('Blokir terbaru') }}</option>
                    <option value="events" @selected(($filters['sort'] ?? '') === 'events')>{{ __('Event terbanyak') }}</option>
                    <option value="blocks" @selected(($filters['sort'] ?? '') === 'blocks')>{{ __('Blokir terbanyak') }}</option>
                    <option value="review" @selected(($filters['sort'] ?? '') === 'review')>{{ __('Status tinjauan') }}</option>
                </select>
            </div>
            <div>
                <label class="sec-label" for="report_per_page">{{ __('Show') }}</label>
                <select id="report_per_page" name="per_page" class="sec-select">
                    @foreach ([10, 25, 50] as $n)
                        <option value="{{ $n }}" @selected(($filters['per_page'] ?? 10) == $n)>{{ $n }} {{ __('IP') }} / {{ __('page') }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="sec-btn sec-btn-primary">{{ __('Filter') }}</button>
            <a href="{{ $urls['report'] }}" class="sec-btn sec-btn-secondary">{{ __('Reset') }}</a>
        </div>
    </form>
</div>

<div class="sec-card">
    <div class="sec-card-header" style="display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; align-items: center;">
        <h2 class="sec-card-title">{{ __('Export untuk analisis') }}</h2>
        <div class="sec-report-actions">
            <a class="sec-btn sec-btn-primary" href="{{ $urls['export'].'?'.http_build_query($exportQuery + ['dataset' => 'zip']) }}">{{ __('Unduh ZIP lengkap') }}</a>
            <a class="sec-btn sec-btn-secondary" href="{{ $urls['export'].'?'.http_build_query($exportQuery + ['dataset' => 'summary']) }}">{{ __('CSV ringkasan IP') }}</a>
            <a class="sec-btn sec-btn-secondary" href="{{ $urls['export'].'?'.http_build_query($exportQuery + ['dataset' => 'timeline']) }}">{{ __('CSV linimasa') }}</a>
            <a class="sec-btn sec-btn-ghost" href="{{ $urls['export'].'?'.http_build_query($exportQuery + ['dataset' => 'blocks']) }}">{{ __('CSV catatan blokir') }}</a>
        </div>
    </div>
    <p class="sec-report-note">
        {{ __('ZIP berisi catatan penjelasan, ringkasan per IP, seluruh catatan blokir, dan linimasa request sampai diblokir. CSV memakai UTF-8 agar terbuka rapi di Excel.') }}
        {{ __('Campuran') }}: {{ number_format($stats['campuran'] ?? 0) }}
        · {{ __('Tanpa jejak log') }}: {{ number_format($stats['tanpa_jejak'] ?? 0) }}
        · {{ __('Catatan blokir') }}: {{ number_format($stats['blocks'] ?? 0) }}
    </p>
</div>

<div class="sec-card sec-card-flush">
    <div class="sec-card-header">
        <h2 class="sec-card-title" id="blocked-ip-summary-heading">{{ __('Ringkasan per IP') }} ({{ number_format($groups->total()) }})</h2>
    </div>
    <div class="sec-table-wrap" tabindex="0" role="region" aria-labelledby="blocked-ip-summary-caption">
        <table class="sec-table">
            <caption id="blocked-ip-summary-caption" class="sec-caption">{{ __('Satu baris per alamat IP beserta hasil tinjauan awal') }}</caption>
            <thead>
                <tr>
                    <th scope="col">{{ __('IP address') }}</th>
                    <th scope="col">{{ __('Tinjauan') }}</th>
                    <th scope="col">{{ __('Blokir') }}</th>
                    <th scope="col">{{ __('Event sampai blokir') }}</th>
                    <th scope="col">{{ __('Tingkat tertinggi') }}</th>
                    <th scope="col">{{ __('Jenis event') }}</th>
                    <th scope="col">{{ __('Terakhir diblokir') }}</th>
                    <th scope="col">{{ __('Alasan') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($groups as $group)
                    @php $review = $group['review'] ?? 'tanpa_jejak'; @endphp
                    <tr>
                        <th scope="row" class="sec-font-mono">
                            <a href="#ip-{{ md5($group['ip_address']) }}">{{ $group['ip_address'] }}</a>
                        </th>
                        <td>
                            <span class="sec-badge {{ $reviewBadges[$review] ?? 'sec-badge-low' }}">{{ $reviewLabels[$review] ?? $review }}</span>
                        </td>
                        <td>{{ number_format($group['block_count']) }} / {{ number_format($group['active_count']) }} {{ __('aktif') }}</td>
                        <td>{{ number_format($group['leading_event_count']) }}</td>
                        <td>{{ $group['max_threat_level'] ?: '—' }}</td>
                        <td style="max-width: 220px;">{{ implode(', ', array_keys($group['event_types'] ?? [])) ?: '—' }}</td>
                        <td class="sec-font-mono" style="font-size: 12px; white-space: nowrap;">
                            {{ ! empty($group['last_blocked_at']) ? $DV::formatDate($group['last_blocked_at'], 'd M Y H:i:s') : '—' }}
                        </td>
                        <td style="max-width: 240px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="{{ implode(' | ', $group['reasons'] ?? []) }}">
                            {{ implode(' | ', $group['reasons'] ?? []) ?: '—' }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" style="text-align: center; color: var(--sec-text-muted); padding: 32px;">{{ __('Tidak ada IP terblokir untuk filter ini.') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="sec-datatable-footer">
        <div>
            @if ($groups->total() > 0)
                {{ __('Showing') }} <span style="font-weight: 600; color: var(--sec-text);">{{ $groups->firstItem() }}</span>
                {{ __('to') }} <span style="font-weight: 600; color: var(--sec-text);">{{ $groups->lastItem() }}</span>
                {{ __('of') }} <span style="font-weight: 600; color: var(--sec-text);">{{ number_format($groups->total()) }}</span> {{ __('IP') }}
            @else
                {{ __('Showing 0 entries') }}
            @endif
        </div>
        <div>
            {{ $groups->links('pages.pasax.pagination') }}
        </div>
    </div>
</div>

@foreach ($groups as $group)
    @php
        $review = $group['review'] ?? 'tanpa_jejak';
        $anchor = 'ip-'.md5($group['ip_address']);
        $loc = $group['location'] ?? null;
        $captionId = $anchor.'-timeline';
    @endphp
    <article class="sec-card sec-report-group" id="{{ $anchor }}">
        <div class="sec-card-header" style="display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; align-items: center;">
            <h2 class="sec-card-title sec-font-mono">{{ $group['ip_address'] }}</h2>
            <span class="sec-badge {{ $reviewBadges[$review] ?? 'sec-badge-low' }}">{{ $reviewLabels[$review] ?? $review }}</span>
        </div>

        <div class="sec-report-meta">
            <div>
                <div class="sec-report-k">{{ __('Lokasi') }}</div>
                <div class="sec-report-v">
                    @if (is_array($loc))
                        {{ $DV::countryFlag($loc['country_code'] ?? null) }}
                        {{ $loc['country'] ?? __('Tidak diketahui') }}
                        @if (! empty($loc['city']))
                            · {{ $loc['city'] }}
                        @endif
                    @else
                        —
                    @endif
                </div>
            </div>
            <div>
                <div class="sec-report-k">{{ __('Pertama diblokir') }}</div>
                <div class="sec-report-v sec-font-mono">{{ ! empty($group['first_blocked_at']) ? $DV::formatDate($group['first_blocked_at'], 'd M Y H:i:s') : '—' }}</div>
            </div>
            <div>
                <div class="sec-report-k">{{ __('Terakhir diblokir') }}</div>
                <div class="sec-report-v sec-font-mono">{{ ! empty($group['last_blocked_at']) ? $DV::formatDate($group['last_blocked_at'], 'd M Y H:i:s') : '—' }}</div>
            </div>
            <div>
                <div class="sec-report-k">{{ __('Lingkup / sumber') }}</div>
                <div class="sec-report-v">{{ implode(', ', $group['scopes'] ?? []) ?: '—' }} · {{ implode(', ', $group['sources'] ?? []) ?: '—' }}</div>
            </div>
            <div>
                <div class="sec-report-k">{{ __('Perangkat') }}</div>
                <div class="sec-report-v sec-font-mono">{{ implode(', ', $group['device_ids'] ?? []) ?: '—' }}</div>
            </div>
            <div>
                <div class="sec-report-k">{{ __('Hits setelah blokir') }}</div>
                <div class="sec-report-v">{{ number_format($group['hit_count'] ?? 0) }} · {{ __('event setelah blokir') }}: {{ number_format($group['after_event_count'] ?? 0) }}</div>
            </div>
        </div>

        @if (! empty($group['review_notes']))
            <ul class="sec-review-notes">
                @foreach ($group['review_notes'] as $note)
                    <li>{{ $note }}</li>
                @endforeach
            </ul>
        @endif

        <h3 class="sec-card-title" style="margin: 16px 0 8px; font-size: 14px;">{{ __('Catatan blokir IP ini') }}</h3>
        <div class="sec-table-wrap" tabindex="0" role="region" aria-labelledby="{{ $anchor }}-blocks-caption">
            <table class="sec-table">
                <caption id="{{ $anchor }}-blocks-caption" class="sec-caption">{{ __('Riwayat sanksi untuk') }} {{ $group['ip_address'] }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('ID') }}</th>
                        <th scope="col">{{ __('Waktu') }}</th>
                        <th scope="col">{{ __('Scope') }}</th>
                        <th scope="col">{{ __('Sumber') }}</th>
                        <th scope="col">{{ __('Alasan') }}</th>
                        <th scope="col">{{ __('Status') }}</th>
                        <th scope="col">{{ __('Detail') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($group['blocks'] as $block)
                        <tr>
                            <th scope="row">{{ $block['id'] }}</th>
                            <td class="sec-font-mono" style="font-size: 12px;">{{ ! empty($block['blocked_at']) ? $DV::formatDate($block['blocked_at'], 'd M Y H:i:s') : '—' }}</td>
                            <td>{{ $block['block_scope'] }}</td>
                            <td>{{ $block['source'] }}</td>
                            <td>{{ $block['reason'] ?: '—' }}</td>
                            <td>{{ ! empty($block['is_active']) ? __('Active') : __('Inactive') }}</td>
                            <td>
                                <a class="sec-btn sec-btn-ghost sec-btn-sm" href="{{ str_replace('__ID__', (string) $block['id'], $urls['show']) }}">{{ __('Detail') }}</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <h3 class="sec-card-title" style="margin: 16px 0 8px; font-size: 14px;">{{ __('Yang dilakukan sampai diblokir') }}</h3>
        <div class="sec-chip-row" style="margin-bottom: 10px;">
            @forelse (($group['paths'] ?? []) as $path => $count)
                <span class="sec-badge sec-badge-low" title="{{ $path }}">{{ $path }} ({{ $count }})</span>
            @empty
                <span class="sec-report-note">{{ __('Tidak ada path tercatat pada jendela log.') }}</span>
            @endforelse
        </div>
        @if (! empty($group['evidence_samples']))
            <p class="sec-report-note" style="margin-bottom: 10px;">
                {{ __('Contoh evidence') }}:
                {{ implode(' · ', $group['evidence_samples']) }}
            </p>
        @endif
        @if (! empty($group['user_agents']))
            <p class="sec-report-note" style="margin-bottom: 10px;">
                {{ __('User-Agent') }}:
                {{ implode(' · ', $group['user_agents']) }}
            </p>
        @endif

        <div class="sec-table-wrap" tabindex="0" role="region" aria-labelledby="{{ $captionId }}">
            <table class="sec-table">
                <caption id="{{ $captionId }}" class="sec-caption">{{ __('Linimasa request') }} {{ $group['ip_address'] }} {{ __('sampai diblokir') }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('Waktu') }}</th>
                        <th scope="col">{{ __('Event') }}</th>
                        <th scope="col">{{ __('Level') }}</th>
                        <th scope="col">{{ __('Request') }}</th>
                        <th scope="col">{{ __('Rule / evidence') }}</th>
                        <th scope="col">{{ __('Fase') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse (($group['timeline'] ?? []) as $event)
                        <tr>
                            <th scope="row" class="sec-font-mono" style="font-size: 12px; white-space: nowrap;">
                                @if (! empty($urls['logShow']))
                                    <a href="{{ str_replace('__ID__', (string) $event['id'], $urls['logShow']) }}">{{ $DV::formatDate($event['created_at'], 'd M Y H:i:s') }}</a>
                                @else
                                    {{ $DV::formatDate($event['created_at'], 'd M Y H:i:s') }}
                                @endif
                            </th>
                            <td>{{ $event['event_type'] }}</td>
                            <td>{{ $event['threat_level'] }}</td>
                            <td class="sec-font-mono" style="font-size: 12px;">{{ $event['method'] }} {{ $event['path'] }}</td>
                            <td style="max-width: 280px;">
                                <div>{{ $event['rule_label'] ?: '—' }}</div>
                                @if (! empty($event['evidence']))
                                    <div class="sec-report-note">{{ $event['evidence'] }}</div>
                                @endif
                            </td>
                            <td>{{ $event['phase'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" style="text-align: center; color: var(--sec-text-muted); padding: 20px;">{{ __('Tidak ada log request pada jendela sebelum blokir.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if (! empty($group['timeline_truncated']))
            <p class="sec-report-note" style="margin-top: 8px;">{{ __('Linimasa di halaman ini dipotong. Unduh CSV linimasa untuk urutan yang lebih lengkap.') }}</p>
        @endif
    </article>
@endforeach
@endsection
