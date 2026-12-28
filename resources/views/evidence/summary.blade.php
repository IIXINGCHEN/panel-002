{{-- The readable half of an evidence pack: printable, with nothing loaded from outside. --}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $workspace->name }}: evidence for {{ $frameworkLabel }}</title>
<style>
    :root { --ink: #16151c; --muted: #6b6a75; --faint: #9a99a3; --line: #e6e5ea; --soft: #f6f6f8; --blue: #3346d3; --good: #1d8a52; --bad: #c2412e; }
    * { box-sizing: border-box; }
    body { margin: 0; font: 14px/1.55 -apple-system, BlinkMacSystemFont, "Segoe UI", Inter, Helvetica, Arial, sans-serif; color: var(--ink); background: #fff; }
    main { max-width: 860px; margin: 0 auto; padding: 48px 40px 64px; }
    h1 { font-size: 26px; line-height: 1.25; letter-spacing: -0.02em; margin: 0 0 6px; font-weight: 600; }
    h2 { font-size: 16px; letter-spacing: -0.01em; margin: 40px 0 12px; font-weight: 600; }
    p { margin: 0 0 10px; }
    .muted { color: var(--muted); }
    .faint { color: var(--faint); }
    .meta { display: flex; flex-wrap: wrap; gap: 4px 24px; margin: 14px 0 0; color: var(--muted); font-size: 13px; }
    .note { margin-top: 22px; padding: 12px 14px; border: 1px solid var(--line); border-radius: 8px; background: var(--soft); font-size: 13px; color: var(--muted); }
    .tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
    .tile { border: 1px solid var(--line); border-radius: 10px; padding: 14px; }
    .tile b { display: block; font-size: 22px; line-height: 1.2; letter-spacing: -0.02em; font-weight: 600; margin: 4px 0 2px; }
    .tile span { font-size: 12.5px; color: var(--muted); }
    table { width: 100%; border-collapse: collapse; font-size: 13px; }
    th { text-align: left; font-weight: 500; color: var(--muted); border-bottom: 1px solid var(--line); padding: 8px 10px 8px 0; }
    td { border-bottom: 1px solid var(--line); padding: 9px 10px 9px 0; vertical-align: top; }
    td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
    code { font: 12px/1.4 ui-monospace, SFMono-Regular, Menlo, monospace; background: var(--soft); padding: 1px 5px; border-radius: 4px; white-space: nowrap; }
    .good { color: var(--good); } .bad { color: var(--bad); }
    footer { margin-top: 48px; font-size: 12px; color: var(--faint); }
    @media (max-width: 640px) { main { padding: 28px 18px 40px; } .tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media print { main { padding: 0; } h2 { break-after: avoid; } tr, .tile { break-inside: avoid; } }
</style>
</head>
<body>
<main>
    <p class="muted" style="font-size: 13px; margin-bottom: 8px;">Evidence pack · {{ $frameworkLabel }}</p>
    <h1>{{ $workspace->name }}</h1>
    <div class="meta">
        <span>{{ $from->utc()->format('j M Y') }} to {{ $to->utc()->format('j M Y') }}</span>
        <span>Made {{ now()->utc()->format('j M Y, H:i') }} UTC{{ $by ? ' by '.$by->name : '' }}</span>
        <span>From ServerOS</span>
    </div>
    <p class="note">
        This pack is evidence for an auditor, taken from the workspace’s record in ServerOS. It shows what happened and who did it;
        it doesn’t say on its own that a control is met. <code>manifest.json</code> holds a SHA-256 hash of every file, so a file changed after it was made can be spotted.
    </p>

    @php($p = $summary['patches'])
    @php($a = $summary['access'])
    @php($c = $summary['changes'])
    @php($b = $summary['backups'])

    <h2>At a glance</h2>
    <div class="tiles">
        <div class="tile"><span>Vulnerabilities fixed</span><b>{{ number_format($p['fixed']) }}</b><span>{{ $p['open'] }} still open, {{ $p['overdue'] }} past target</span></div>
        <div class="tile"><span>Members</span><b>{{ $a['members'] }}</b><span>{{ $a['twoFactor'] }} with two-factor, {{ $a['sso'] }} with single sign-on</span></div>
        <div class="tile"><span>Deploys</span><b>{{ number_format($c['deploys']) }}</b><span>{{ $c['deploysFailed'] }} failed · {{ number_format($c['total']) }} changes in all</span></div>
        <div class="tile"><span>Backups</span><b>{{ number_format($b['runs']) }}</b><span>{{ $b['failed'] }} failed · {{ $b['restores'] }} restores · {{ $b['covered'] }} of {{ $b['machines'] }} machines</span></div>
    </div>

    <h2>How fast security fixes went on</h2>
    @if ($p['severities'] === [])
        <p class="muted">No known vulnerabilities were found or fixed in this period.</p>
    @else
        <table>
            <thead><tr><th>Severity</th><th class="num">Target</th><th class="num">Fixed</th><th class="num">Median days</th><th class="num">On target</th><th class="num">Still open</th><th class="num">Past target</th></tr></thead>
            <tbody>
            @foreach ($p['severities'] as $row)
                <tr>
                    <td style="text-transform: capitalize;">{{ $row['severity'] }}</td>
                    <td class="num">{{ $row['target'] === null ? '–' : $row['target'].' days' }}</td>
                    <td class="num">{{ $row['fixed'] }}</td>
                    <td class="num">{{ $row['median'] ?? '–' }}</td>
                    <td class="num {{ $row['onTarget'] === null ? '' : ($row['onTarget'] >= 90 ? 'good' : 'bad') }}">{{ $row['onTarget'] === null ? '–' : $row['onTarget'].'%' }}</td>
                    <td class="num">{{ $row['open'] }}</td>
                    <td class="num {{ $row['overdue'] > 0 ? 'bad' : '' }}">{{ $row['overdue'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="faint" style="font-size: 12.5px; margin-top: 8px;">Days are from when ServerOS first found a vulnerability on the machine to the check after its fix went on. Still open is counted at the end of the period. {{ number_format($p['updates']) }} update runs finished in the period.</p>
    @endif

    <h2>Access</h2>
    <table>
        <tbody>
            <tr><td>Members</td><td class="num">{{ $a['members'] }}</td></tr>
            <tr><td>With two-factor sign-in</td><td class="num">{{ $a['twoFactor'] }}</td></tr>
            <tr><td>With single sign-on</td><td class="num">{{ $a['sso'] }}</td></tr>
            <tr><td>API and MCP keys</td><td class="num">{{ $a['keys'] }}</td></tr>
            <tr><td>SSH access on a machine</td><td class="num">{{ $a['ssh'] }}</td></tr>
            <tr><td>Changes to members and roles in the period</td><td class="num">{{ $a['changes'] }}</td></tr>
        </tbody>
    </table>
    <p class="faint" style="font-size: 12.5px; margin: 8px 0 14px;">Who has access is counted on the day the pack was made.</p>
    @if ($a['lastReview'])
        <p>Last access review: {{ \Carbon\CarbonImmutable::parse($a['lastReview']['at'])->utc()->format('j M Y') }} by {{ $a['lastReview']['by'] }}, {{ $a['lastReview']['kept'] }} kept and {{ $a['lastReview']['removed'] }} marked to remove. {{ $a['reviews'] }} in the period.</p>
    @else
        <p class="bad">No access review in this period.</p>
    @endif

    <h2>Controls and where the evidence is</h2>
    <table>
        <thead><tr><th style="width: 22%;">Control</th><th>What the files show</th><th style="width: 24%;">Files</th></tr></thead>
        <tbody>
        @foreach ($controls as $control)
            <tr>
                <td><b>{{ $control['id'] }}</b><br><span class="muted">{{ $control['name'] }}</span></td>
                <td>{{ $control['shows'] }}</td>
                <td>{!! collect($control['files'])->map(fn ($file) => '<code>'.e($file).'</code>')->implode('<br>') !!}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <h2>Fix targets</h2>
    <p class="muted">
        {{ collect($targets)->map(fn ($days, $severity) => ucfirst($severity).': '.$days.' days')->implode(', ') }}.
    </p>

    <footer>{{ $frameworkLabel === 'SOC 2' ? 'Controls from the AICPA Trust Services Criteria (2017).' : 'Controls from ISO/IEC 27001:2022, Annex A.' }} Times are in UTC.</footer>
</main>
</body>
</html>
