@extends('layouts.admin')
@section('title', 'Attendance Machine')
@section('content')
@php $showAdd = $devices->isEmpty() || $errors->hasAny(['name', 'timezone']) && ! old('_device'); @endphp
<x-list.header icon="fa-fingerprint" title="Attendance Machine" eyebrow="Attendance" subtitle="Hikvision face and fingerprint punches mark students present or late in their running class">
    <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#add-device-panel" aria-expanded="{{ $showAdd ? 'true' : 'false' }}" aria-controls="add-device-panel"><i class="fas fa-plus me-1" aria-hidden="true"></i>Add machine</button>
</x-list.header>
<x-list.kpis :items="$kpis" />

{{-- Add machine --}}
<div id="add-device-panel" class="collapse {{ $showAdd ? 'show' : '' }} mb-4">
    <section class="panel" aria-labelledby="add-device">
        <div class="panel-heading"><h2 id="add-device"><i class="fas fa-plus-circle me-1 text-primary" aria-hidden="true"></i>Add a machine</h2></div>
        <form method="post" action="{{ route('biometric.store') }}" class="row g-3 align-items-end pad-panel">
            @csrf
            <div class="col-md-5"><label class="form-label" for="name">Machine name</label><input class="form-control" id="name" name="name" placeholder="e.g. Main gate" maxlength="100" value="{{ old('_device') ? '' : old('name') }}" required>
                <div class="form-text">Any name that tells you where it is.</div></div>
            <div class="col-md-4"><label class="form-label" for="timezone">Machine time zone</label><input class="form-control" id="timezone" name="timezone" value="{{ old('_device') ? config('app.timezone') : old('timezone', config('app.timezone')) }}" required>
                <div class="form-text">Usually {{ config('app.timezone') }}.</div></div>
            <div class="col-md-3"><button class="btn btn-primary w-100">Add machine</button><div class="form-text">&nbsp;</div></div>
            <p class="form-text mb-0">After adding, a setup guide for that machine opens below. Active students, teachers and staff are queued for sync. Adding a machine here does not connect the physical terminal.</p>
        </form>
    </section>
</div>

{{-- How it works, in plain words --}}
<section class="panel mb-4" aria-labelledby="how-heading">
    <div class="panel-heading"><h2 id="how-heading"><i class="fas fa-route me-1 text-primary" aria-hidden="true"></i>How a machine connects</h2></div>
    <div class="pad-panel">
        <p class="small">Choose <strong>one</strong> way for punches to reach this portal. Your machine has an ISUP menu, so use <strong>A</strong>.</p>

        <h3 class="h6">A. ISUP 5.0 through your HikvisionIsupServer (recommended)</h3>
        <ol class="small">
            <li><strong>Add the machine here.</strong> Its setup guide below shows a <strong>Full push URL</strong>.</li>
            <li><strong>On the ISUP server</strong> (the .NET HikvisionIsupServer on your VPS), set these values in <code>appsettings.json</code> or as environment variables, then restart the service:
                <ul>
                    <li><code>HikvisionIsup:IsupKey</code> = a private key you choose (same key goes on the machine)</li>
                    <li><code>HikvisionIsup:ExpectedDeviceId</code> = the machine's Device ID, e.g. <code>1</code></li>
                    <li><code>HikvisionIsup:Alarm:AdvertisedIp</code> = the server's public IP (if left empty the machine comes online but sends no punches)</li>
                    <li><code>Attendance:Hrms:WebhookUrl</code> = the machine's <strong>Full push URL</strong> from this page</li>
                </ul>
            </li>
            <li><strong>Firewall:</strong> open TCP <code>7660</code> (registration) and TCP <code>7663</code> (events). Keep its API port <code>5080</code> closed to the internet: that API has no password.</li>
            <li><strong>On the machine</strong> (Network → Platform Access / ISUP), fill in the table below and save. Status should turn <em>Online</em>.</li>
            <li><strong>Add people on the machine</strong> with the same <strong>Employee No.</strong> shown in this portal (the ISUP server cannot add users). Type them on the machine, or use the bridge PC (B). Then enroll face/fingerprint on the machine.</li>
            <li><strong>Test:</strong> punch once. It appears in the punch log below within a few seconds.</li>
        </ol>
        <div class="table-responsive">
            <table class="table table-sm">
                <caption>Machine ISUP screen. Values must match the ISUP server's settings.</caption>
                <thead><tr><th scope="col">Machine field</th><th scope="col">Value</th></tr></thead>
                <tbody>
                    <tr><th scope="row">Enable / Protocol version</th><td>On, <strong>ISUP 5.0</strong></td></tr>
                    <tr><th scope="row">Server address</th><td>Public IP of the ISUP server</td></tr>
                    <tr><th scope="row">Port</th><td><code>7660</code></td></tr>
                    <tr><th scope="row">Device ID</th><td>Same as <code>ExpectedDeviceId</code>, e.g. <code>1</code> (not a student's Employee No.)</td></tr>
                    <tr><th scope="row">ISUP encryption key</th><td>Same as <code>IsupKey</code></td></tr>
                </tbody>
            </table>
        </div>
        <p class="small">Troubleshooting: stuck on <em>Registering</em> → wrong key or port 7660 blocked. <em>Online</em> but no punches → set <code>AdvertisedIp</code> and open port 7663. Punch in the ISUP server's log but not here → check <code>WebhookUrl</code>. One ISUP server sends to one webhook URL, so it serves one machine on this page.</p>

        <h3 class="h6">B. HTTP Listening + Windows bridge PC (only if your firmware has HTTP Listening)</h3>
        <div class="conn-grid mb-0">
            <div class="conn-card"><div class="conn-step">Step 1</div><h3>Add the machine here</h3><p class="conn-fix">The system creates its private push URL and bridge key.</p></div>
            <div class="conn-card"><div class="conn-step">Step 2</div><h3>Machine → server</h3><p class="conn-fix">Enter the push address below in the machine's HTTP Listening screen.</p></div>
            <div class="conn-card"><div class="conn-step">Step 3</div><h3>Bridge PC → machine</h3><p class="conn-fix">A Windows PC on the same network sends students and teachers to the machine every minute.</p></div>
            <div class="conn-card"><div class="conn-step">Step 4</div><h3>Enroll &amp; test</h3><p class="conn-fix">Enroll faces/fingerprints on the machine, punch once and check the punch log below.</p></div>
        </div>
    </div>
</section>

@if($devices->isEmpty())
    <div class="panel pad-panel mb-4 text-center text-muted"><i class="fas fa-fingerprint fa-2x mb-2 d-block" aria-hidden="true"></i>No machine yet. Use <strong>Add machine</strong> above to start.</div>
@endif

@foreach($devices as $device)
    @php
        $h = $health[$device->id];
        $overall = ['ok' => ['tone-ok', 'Connected'], 'warn' => ['tone-warn', 'Check connection'],
            'bad' => ['tone-bad', 'Needs attention'], 'muted' => ['tone-muted', 'Not set up yet']][$h['overall']];
        $counts = $sync[$device->id] ?? collect();
        $lastFail = ($failed[$device->id] ?? collect())->first();
        $log = $activity[$device->id] ?? collect();
        $conn = $connection[$device->id];
        $punchTotal = (int) ($punchCounts[$device->id] ?? 0);
        $done = ['machine' => (bool) $device->last_seen_at, 'bridge' => (bool) $device->bridge_seen_at, 'users' => ($counts['synced'] ?? 0) > 0];
        $configFile = 'C:\LGL\hikvision-bridge-'.$device->id.'.json';
        $runOnce = 'powershell -NoProfile -ExecutionPolicy Bypass -File C:\LGL\hikvision-bridge.ps1 -Config '.$configFile;
        $schedule = 'schtasks /Create /SC MINUTE /MO 1 /TN "LGL Hikvision Bridge '.$device->id.'" /RU SYSTEM /TR "'.$runOnce.'"';
        $editing = old('_device') == $device->id;
    @endphp
    <section class="panel mb-4" id="device-{{ $device->id }}" aria-labelledby="device-title-{{ $device->id }}">
        <div class="panel-heading">
            <h2 id="device-title-{{ $device->id }}"><i class="fas fa-server me-1 text-muted" aria-hidden="true"></i>{{ $device->name }} @if($device->branch_id)<span class="status-pill tone-muted" title="Branch">{{ \App\Support\BranchContext::labelFor($device->branch_id) }}</span>@endif @unless($device->is_active)<span class="status-pill tone-muted">Inactive</span>@endunless</h2>
            <div class="d-flex align-items-center gap-2">
                <span class="status-pill {{ $overall[0] }}">{{ $overall[1] }}</span>
                <x-list.row-menu :label="$device->name">
                    <li><button class="dropdown-item" type="button" data-bs-toggle="collapse" data-bs-target="#edit-{{ $device->id }}"><i class="fas fa-pen me-2" aria-hidden="true"></i>Edit / deactivate</button></li>
                    <li><a class="dropdown-item" href="{{ route('biometric.index') }}#device-{{ $device->id }}"><i class="fas fa-rotate me-2" aria-hidden="true"></i>Refresh check</a></li>
                    <li><hr class="dropdown-divider"></li>
                    <li><button class="dropdown-item text-danger" type="button" data-bs-toggle="collapse" data-bs-target="#edit-{{ $device->id }}"><i class="fas fa-trash me-2" aria-hidden="true"></i>Delete machine</button></li>
                </x-list.row-menu>
            </div>
        </div>
        <div class="pad-panel">
            {{-- Connection check: three traffic-lights the Admin can read without opening the bridge PC's log file. --}}
            <div class="conn-grid">
                @foreach($h['checks'] as $c)
                    <div class="conn-card">
                        <div class="conn-step">{{ $c['title'] }}</div>
                        <h3><span class="conn-dot dot-{{ $c['tone'] }}"></span>{{ $c['desc'] }}</h3>
                        <p class="conn-label">{{ $c['label'] }}</p>
                        @if($c['fix'])<p class="conn-fix">{{ $c['fix'] }}</p>@endif
                    </div>
                @endforeach
            </div>
            @if($lastFail)
                <div class="conn-alert">
                    <strong>Latest error</strong> — {{ $lastFail->employee_no }} · {{ $lastFail->user?->name ?? $lastFail->name }} ({{ $lastFail->action }}, {{ $lastFail->attempts }} {{ \Illuminate\Support\Str::plural('try', $lastFail->attempts) }})
                    <code>{{ \Illuminate\Support\Str::limit($lastFail->last_error, 240) }}</code>
                </div>
            @endif
            <div class="conn-actions">
                <form method="post" action="{{ route('biometric.resync', $device) }}" data-confirm="Send all active students and teachers to this machine again?">@csrf<button class="btn btn-outline-primary btn-sm" @disabled(! $device->is_active)><i class="fas fa-users me-1" aria-hidden="true"></i>Send all users again</button></form>
                <a class="btn btn-outline-secondary btn-sm" href="{{ route('biometric.index') }}#device-{{ $device->id }}"><i class="fas fa-rotate me-1" aria-hidden="true"></i>Refresh check</a>
            </div>

            <details class="mb-3" @if($h['overall'] !== 'ok') open @endif>
                <summary class="fw-semibold">Setup guide for {{ $device->name }}</summary>
                <ol class="setup-steps mt-3">
                    <li @class(['is-done' => $done['machine']])>
                        <h3>Send punches to this portal</h3>
                        <p><strong>ISUP (A):</strong> copy the <strong>Full push URL</strong> below into the ISUP server's <code>Attendance:Hrms:WebhookUrl</code>. Nothing from this step goes on the machine.<br>
                        <strong>HTTP Listening (B):</strong> enter the host, port and URL below in the machine's HTTP Listening screen.</p>
                        <label class="form-label small mb-1" for="host-{{ $device->id }}">Destination IP / domain</label>
                        <div class="copy-field"><input class="form-control form-control-sm" id="host-{{ $device->id }}" value="{{ $conn['host'] }}" readonly><button class="btn btn-outline-secondary btn-sm" type="button" data-copy-target="host-{{ $device->id }}" data-copy-label="Copy">Copy</button></div>
                        <label class="form-label small mb-1" for="port-{{ $device->id }}">Port</label>
                        <div class="copy-field"><input class="form-control form-control-sm" id="port-{{ $device->id }}" value="{{ $conn['port'] }}" readonly><button class="btn btn-outline-secondary btn-sm" type="button" data-copy-target="port-{{ $device->id }}" data-copy-label="Copy">Copy</button></div>
                        <label class="form-label small mb-1" for="path-{{ $device->id }}">URL</label>
                        <div class="copy-field"><input class="form-control form-control-sm" id="path-{{ $device->id }}" value="{{ $conn['path'] }}" readonly><button class="btn btn-outline-secondary btn-sm" type="button" data-copy-target="path-{{ $device->id }}" data-copy-label="Copy">Copy</button></div>
                        <p class="small text-muted mb-1">Full push URL (ISUP server webhook, or a screen that asks for one address):</p>
                        <div class="copy-field"><input class="form-control form-control-sm" id="url-{{ $device->id }}" value="{{ $conn['url'] }}" readonly aria-label="Full push URL"><button class="btn btn-outline-secondary btn-sm" type="button" data-copy-target="url-{{ $device->id }}" data-copy-label="Copy">Copy</button></div>
                        <p class="small">Protocol <strong>{{ $conn['https'] ? 'HTTPS' : 'HTTP' }}</strong>, event format <strong>JSON</strong>. Use HTTPS for internet delivery. Keep this URL private: anyone with it can send punches.</p>
                    </li>
                    <li @class(['is-done' => $done['bridge']])>
                        <h3>Set up the bridge PC (optional with ISUP)</h3>
                        <p>The bridge only copies names and Employee Nos. to the machine over the local network. Skip it if you type people on the machine yourself. It does not carry punches.</p>
                        <p>Use an always-on Windows PC on the same network as the machine. Create the folder <code>C:\LGL</code> and download both files into it:</p>
                        <p class="d-flex flex-wrap gap-2">
                            <a class="btn btn-outline-primary btn-sm" href="{{ route('biometric.bridge-script') }}"><i class="fas fa-download me-1" aria-hidden="true"></i>Bridge program (.ps1)</a>
                            <a class="btn btn-outline-primary btn-sm" href="{{ route('biometric.bridge-config', $device) }}"><i class="fas fa-download me-1" aria-hidden="true"></i>Config for {{ $device->name }} (.json)</a>
                        </p>
                        <p>Open the .json file in Notepad and set <code>DeviceUrl</code> (the machine's IP, e.g. <code>http://192.168.1.64</code>), <code>DeviceUser</code> and <code>DevicePassword</code> of the machine's admin account. The password stays on that PC only.</p>
                        <p class="mb-1">Test once in PowerShell, then check the .log file next to it:</p>
                        <div class="copy-field"><input class="form-control form-control-sm" id="run-{{ $device->id }}" value="{{ $runOnce }}" readonly aria-label="Test command"><button class="btn btn-outline-secondary btn-sm" type="button" data-copy-target="run-{{ $device->id }}" data-copy-label="Copy">Copy</button></div>
                        <p class="mb-1">Make it run every minute (Command Prompt as administrator):</p>
                        <div class="copy-field"><input class="form-control form-control-sm" id="task-{{ $device->id }}" value="{{ $schedule }}" readonly aria-label="Scheduled task command"><button class="btn btn-outline-secondary btn-sm" type="button" data-copy-target="task-{{ $device->id }}" data-copy-label="Copy">Copy</button></div>
                    </li>
                    <li @class(['is-done' => $done['users']])>
                        <h3>Enroll faces and fingerprints</h3>
                        <p>Register the student in the portal and click Sync now. This queues their profile; it does not prove the machine received it. After a successful device response, check that the student appears on the terminal with the same name and Employee No. Then enroll their face and fingerprint on the terminal. Profile sync does not enroll or transfer biometrics.</p>
                    </li>
                    <li @class(['is-done' => $punchTotal > 0])>
                        <h3>Make a test punch</h3>
                        <p class="mb-0">Check the machine's date, time and time zone, then punch once. The punch should appear in the punch log below within a few seconds.</p>
                    </li>
                </ol>
            </details>

            <details class="mb-3">
                <summary class="fw-semibold">Connection log &mdash; last {{ $log->count() }} sync results</summary>
                @if($log->isEmpty())
                    <p class="form-text mt-2 mb-0">No sync attempts yet. Once the bridge PC runs, each user it sends to the machine shows here with the result &mdash; no need to open the .log file on the bridge PC.</p>
                @else
                    <div class="table-responsive">
                        <table class="conn-log">
                            <thead><tr><th>Time</th><th>Person</th><th>Action</th><th>Result</th></tr></thead>
                            <tbody>
                            @foreach($log as $row)
                                <tr>
                                    <td><time>{{ $row->updated_at?->format('d M h:i A') }}</time></td>
                                    <td>{{ $row->user?->name ?? $row->name }} <span class="cell-sub">{{ $row->employee_no }}</span></td>
                                    <td>{{ ucfirst($row->action) }}</td>
                                    <td>
                                        @if($row->status === 'synced')
                                            <span class="status-pill tone-ok">OK</span>
                                        @else
                                            <span class="status-pill tone-bad">Failed</span>
                                            <span class="cell-sub">{{ \Illuminate\Support\Str::limit($row->last_error, 120) }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </details>

            <div id="edit-{{ $device->id }}" class="collapse {{ $editing ? 'show' : '' }}">
                <div class="border rounded p-3">
                    <h3 class="h6">Edit machine</h3>
                    <form method="post" action="{{ route('biometric.update', $device) }}" class="row g-2">
                        @csrf @method('PUT')
                        <input type="hidden" name="_device" value="{{ $device->id }}">
                        <div class="col-sm-6"><label class="form-label" for="name-{{ $device->id }}">Name</label><input class="form-control" id="name-{{ $device->id }}" name="name" value="{{ $editing ? old('name', $device->name) : $device->name }}" maxlength="100" required></div>
                        <div class="col-sm-6"><label class="form-label" for="tz-{{ $device->id }}">Machine time zone</label><input class="form-control" id="tz-{{ $device->id }}" name="timezone" value="{{ $editing ? old('timezone', $device->timezone) : $device->timezone }}" required></div>
                        <div class="col-12 form-check ms-1"><input class="form-check-input" type="checkbox" id="active-{{ $device->id }}" name="is_active" value="1" @checked($device->is_active)><label class="form-check-label" for="active-{{ $device->id }}">Active (inactive machines are seen but their punches are not recorded)</label></div>
                        <div class="col-12"><button class="btn btn-primary btn-sm">Save</button></div>
                    </form>
                    <hr>
                    <h3 class="h6">Security keys</h3>
                    <p class="small text-muted">Only if a key leaked or the PC/machine was replaced. The old key stops working at once.</p>
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <form method="post" action="{{ route('biometric.regenerate', $device) }}" data-confirm="Create a new push URL? The machine stops sending punches until you enter the new URL on it.">@csrf<button class="btn btn-outline-danger btn-sm">New push URL</button></form>
                        <form method="post" action="{{ route('biometric.bridge-token', $device) }}" data-confirm="Create a new bridge key? The bridge PC stops until you copy the new config file to it.">@csrf<button class="btn btn-outline-danger btn-sm">New bridge key</button></form>
                    </div>
                    <hr>
                    <h3 class="h6 text-danger">Delete machine</h3>
                    @if($punchTotal > 0)
                        <p class="small mb-0">This machine has {{ $punchTotal }} recorded {{ \Illuminate\Support\Str::plural('punch', $punchTotal) }}, which stay part of attendance history, so it cannot be deleted. Untick <strong>Active</strong> above and save to stop using it.</p>
                    @else
                        <p class="small">No punches were recorded from this machine, so it can be deleted. Its queued users are removed from this system; nothing is changed on the machine itself.</p>
                        <form method="post" action="{{ route('biometric.destroy', $device) }}" data-confirm="Delete machine {{ $device->name }}? This cannot be undone.">
                            @csrf @method('DELETE')
                            <button class="btn btn-danger btn-sm"><i class="fas fa-trash me-1" aria-hidden="true"></i>Delete machine</button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </section>
@endforeach

<div class="panel list-panel">
    <div class="panel-heading"><h2>Punch log</h2></div>
    <x-list.toolbar :filters="$filters" search="Search employee no. or name…" :csv="true" :per-page-default="25" />
    <div class="table-responsive">
        <table class="table list-table">
            <thead><tr>
                <x-list.th sort="time" default="-time">Time</x-list.th>
                <th scope="col">Employee no.</th>
                <th scope="col">Person</th>
                <th scope="col">Class</th>
                <th scope="col">Result</th>
                <th scope="col">Machine</th>
            </tr></thead>
            <tbody>
            @forelse($punches as $punch)
                <tr>
                    <td>{{ $punch->punched_at->format('d M Y h:i:s A') }}</td>
                    <td><code>{{ $punch->employee_no }}</code></td>
                    <td>@if($punch->user)<span class="cell-main">{{ $punch->user->name }}</span><span class="cell-sub">{{ ucfirst($punch->user->role) }}</span>@else<span class="text-muted">Not linked</span>@endif</td>
                    <td>@if($punch->classSession)<a href="{{ route('class-sessions.show', $punch->classSession) }}">{{ $punch->classSession->batch?->name }}</a>@else — @endif</td>
                    <td><x-list.status :value="$punch->result" :label="$punch->resultLabel()" /></td>
                    <td>{{ $punch->device?->name }}</td>
                </tr>
            @empty
                <x-list.empty :colspan="6" message="No punches yet. Add a machine, set it up and make a test punch." />
            @endforelse
            </tbody>
        </table>
    </div>
    <x-list.footer :paginator="$punches" label="punches" />
</div>
@endsection
