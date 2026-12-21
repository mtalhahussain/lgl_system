@extends('layouts.admin')
@section('title', 'WhatsApp Reminders')
@section('content')
<x-list.header icon="fab fa-whatsapp" title="WhatsApp Reminders" eyebrow="Settings" subtitle="Connect WhatsApp and configure the fee reminder template">
    <a class="btn btn-outline-primary" href="{{ route('settings.index') }}#whatsapp-settings-heading"><i class="fas fa-cog me-1" aria-hidden="true"></i>On/off &amp; days in Settings</a>
</x-list.header>
<x-list.kpis :items="$kpis" />
@if($branchPanel)
    @php
        $row = $branchPanel['row'];
        $defaults = $branchPanel['defaults'];
        $remindersValue = old('reminders', $row->reminders_enabled === null ? 'default' : ($row->reminders_enabled ? 'on' : 'off'));
        $onDueValue = old('on_due', $row->send_on_due_date === null ? 'default' : ($row->send_on_due_date ? 'yes' : 'no'));
        $modeValue = old('mode', $row->mode ?: 'institute');
    @endphp
    <section class="panel tw:mb-6" aria-labelledby="wa-branch">
        <div class="panel-heading"><h2 id="wa-branch">WhatsApp for {{ $branchPanel['branch']->name }}</h2></div>
        <form method="post" action="{{ route('whatsapp.branch') }}" class="row g-3 pad-panel">
            @csrf @method('PUT')
            <fieldset class="col-12">
                <legend class="form-label fw-semibold">Account used by this branch</legend>
                @foreach($branchPanel['modes'] as $value => $label)
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="mode" id="wa_mode_{{ $value }}" value="{{ $value }}" @checked($modeValue === $value)>
                        <label class="form-check-label" for="wa_mode_{{ $value }}">{{ $label }}</label>
                    </div>
                @endforeach
                <p class="form-text mb-0">Institute account uses <code>WHATSAPP_*</code> from .env. Another branch's account sends from that branch's number. Own account sends from this branch's own Meta number.</p>
                @error('mode')<p class="text-danger mb-0">{{ $message }}</p>@enderror
                @if($branchPanel['sharedBy'])
                    <p class="small text-info-emphasis mb-0">Also used by: {{ implode(', ', $branchPanel['sharedBy']) }}.</p>
                @endif
            </fieldset>
            <div class="col-md-6">
                <label class="form-label" for="source_branch_id">Branch to share</label>
                <select class="form-select" id="source_branch_id" name="source_branch_id" aria-describedby="source-help">
                    <option value="">Choose a branch</option>
                    @foreach($branchPanel['sources'] as $source)
                        <option value="{{ $source->id }}" @selected((int) old('source_branch_id', $row->source_branch_id) === $source->id)>{{ $source->name }} ({{ $source->code }})</option>
                    @endforeach
                </select>
                <div class="form-text" id="source-help">Only for "Another branch's account". Branches with their own account are listed.</div>
                @error('source_branch_id')<p class="text-danger mb-0">{{ $message }}</p>@enderror
            </div>
            <div class="col-12"><h3 class="h6 mb-0">Own account</h3><p class="form-text mb-0">Only for "Own account". Values from WhatsApp Manager → API setup.</p></div>
            <div class="col-md-4">
                <label class="form-label" for="phone_number_id">Phone number ID</label>
                <input class="form-control" id="phone_number_id" name="phone_number_id" inputmode="numeric" maxlength="30" value="{{ old('phone_number_id', $row->phone_number_id) }}">
                @error('phone_number_id')<p class="text-danger mb-0">{{ $message }}</p>@enderror
            </div>
            <div class="col-md-4">
                <label class="form-label" for="business_account_id">WhatsApp Business Account ID</label>
                <input class="form-control" id="business_account_id" name="business_account_id" inputmode="numeric" maxlength="30" value="{{ old('business_account_id', $row->business_account_id) }}">
                <div class="form-text">Optional: needed to read spend.</div>
                @error('business_account_id')<p class="text-danger mb-0">{{ $message }}</p>@enderror
            </div>
            <div class="col-md-4">
                <label class="form-label" for="display_number">Branch WhatsApp number</label>
                <input class="form-control" id="display_number" name="display_number" type="tel" inputmode="tel" maxlength="20" value="{{ old('display_number', $row->display_number ? '+'.$row->display_number : '') }}">
                <div class="form-text">Shown as the default test number.</div>
                @error('display_number')<p class="text-danger mb-0">{{ $message }}</p>@enderror
            </div>
            <div class="col-md-4">
                <label class="form-label" for="template_name">Template name</label>
                <input class="form-control" id="template_name" name="template_name" value="{{ old('template_name', $row->template_name) }}" placeholder="{{ $defaults->template }}">
                <div class="form-text">Blank = institute template name.</div>
                @error('template_name')<p class="text-danger mb-0">{{ $message }}</p>@enderror
            </div>
            <div class="col-md-4">
                <label class="form-label" for="template_language">Template language</label>
                <input class="form-control" id="template_language" name="template_language" value="{{ old('template_language', $row->template_language) }}" placeholder="{{ $defaults->language }}">
                @error('template_language')<p class="text-danger mb-0">{{ $message }}</p>@enderror
            </div>
            <div class="col-md-4">
                <p class="form-label mb-1">Secrets on the server</p>
                <p class="small mb-1">Token: {{ $branchPanel['hasOwnToken'] ? 'own token set' : 'uses WHATSAPP_TOKEN' }}</p>
                <p class="small mb-0">App secret: {{ $branchPanel['hasOwnSecret'] ? 'own secret set' : 'uses WHATSAPP_APP_SECRET' }}</p>
                <div class="form-text">Set <code>WHATSAPP_BRANCH_TOKENS="{{ $branchPanel['branch']->code }}=…"</code> and <code>WHATSAPP_BRANCH_APP_SECRETS</code> in .env, then <code>php artisan config:cache</code>. Tokens are never stored in the database.</div>
            </div>
            <div class="col-12"><h3 class="h6 mb-0">Reminder schedule</h3><p class="form-text mb-0">Default follows Settings (now: reminders {{ $defaults->enabled ? 'on' : 'off' }}, {{ $defaults->daysBefore }} days before, on due date {{ $defaults->onDueDate ? 'yes' : 'no' }}).</p></div>
            <div class="col-md-4">
                <label class="form-label" for="reminders">Automatic reminders</label>
                <select class="form-select" id="reminders" name="reminders">
                    @foreach(['default' => 'Default', 'on' => 'On', 'off' => 'Off'] as $value => $label)
                        <option value="{{ $value }}" @selected($remindersValue === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="days_before">Days before due date</label>
                <input class="form-control" id="days_before" name="days_before" type="number" min="0" max="30" step="1" value="{{ old('days_before', $row->days_before) }}" placeholder="{{ $defaults->daysBefore }}">
                <div class="form-text">Blank = default.</div>
                @error('days_before')<p class="text-danger mb-0">{{ $message }}</p>@enderror
            </div>
            <div class="col-md-4">
                <label class="form-label" for="on_due">Remind on the due date</label>
                <select class="form-select" id="on_due" name="on_due">
                    @foreach(['default' => 'Default', 'yes' => 'Yes', 'no' => 'No'] as $value => $label)
                        <option value="{{ $value }}" @selected($onDueValue === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-12"><button class="btn btn-primary">Save branch WhatsApp</button></div>
        </form>
    </section>
@else
    <p class="alert alert-info">Choose a branch in the top bar to set which WhatsApp account it uses and its reminder schedule.</p>
@endif
@unless($configured)
    <div class="alert alert-warning">WhatsApp is not connected yet. Follow the steps below; nothing is sent until the server has <code>WHATSAPP_TOKEN</code> and <code>WHATSAPP_PHONE_NUMBER_ID</code> in .env.</div>
@endunless
<div class="tw:grid tw:grid-cols-1 tw:gap-5 tw:lg:grid-cols-3 tw:mb-6">
    <section class="panel tw:lg:col-span-2" aria-labelledby="wa-setup">
        <div class="panel-heading"><h2 id="wa-setup">Setup steps</h2></div>
        <div class="pad-panel">
            <ol class="setup-steps">
                <li>
                    <h3>Create the WhatsApp Business account</h3>
                    <p>In Meta Business Manager create a WhatsApp Business account and add the institute number (WhatsApp Manager → Phone numbers).</p>
                </li>
                <li>
                    <h3>Create the message template</h3>
                    <p>Category <strong>Utility</strong>, name <code>{{ $settings['template'] }}</code>, language <code>{{ $settings['language'] }}</code>. Paste this body text exactly, then wait until Meta approves it.</p>
                    <textarea class="form-control font-monospace small mb-2" id="wa_template" rows="3" readonly>{{ $template }}</textarea>
                    <button class="btn btn-outline-secondary btn-sm mb-3" type="button" data-copy-target="wa_template" data-copy-label="Copy template"><i class="fas fa-copy me-1" aria-hidden="true"></i>Copy template</button>
                    <p class="small mb-1">The system fills the variables in this order:</p>
                    <table class="table table-sm small mb-0">
                        <thead><tr><th scope="col">Variable</th><th scope="col">Value sent</th><th scope="col">Test example</th></tr></thead>
                        <tbody>
                        @foreach($variables as $n => $label)
                            @php $placeholder = '{'.'{'.$n.'}'.'}'; @endphp
                            <tr><td><code>{{ $placeholder }}</code></td><td>{{ $label }}</td><td>{{ $sample[$n - 1] ?? '' }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </li>
                <li>
                    <h3>Add the access token to the server</h3>
                    <p>Create a System User with a permanent token (<code>whatsapp_business_messaging</code> permission) and copy the Phone number ID. On the server set <code>WHATSAPP_TOKEN</code> and <code>WHATSAPP_PHONE_NUMBER_ID</code> in <code>.env</code>, then run <code>php artisan config:cache</code>. The token is never stored in the database.</p>
                </li>
                <li>
                    <h3>Send a test message</h3>
                    <p>The test uses the same template with the example values above. The phone should receive:</p>
                    <blockquote class="wa-preview">{{ $preview }}</blockquote>
                    <form method="post" action="{{ route('whatsapp.test') }}" class="row g-2 align-items-end">
                        @csrf
                        <div class="col-sm-8"><label class="form-label" for="phone">Test number ({{ $profile->accountLabel() }})</label><input class="form-control" id="phone" name="phone" type="tel" inputmode="tel" pattern="\+?[0-9]+" title="Digits only, with an optional leading +" placeholder="03001234567" maxlength="20" value="{{ old('phone', $profile->number !== '' ? '+'.$profile->number : '') }}" required></div>
                        <div class="col-sm-4"><button class="btn btn-outline-success w-100" @disabled(! $configured)><i class="fab fa-whatsapp me-1" aria-hidden="true"></i>Send test</button></div>
                    </form>
                    @unless($configured)<p class="form-text mb-0">Available after step 3.</p>@endunless
                </li>
                <li @class(['is-done' => $webhookReady])>
                    <h3>Track delivery (webhook)</h3>
                    <p>In the Meta app dashboard open <strong>WhatsApp → Configuration → Webhook</strong>, enter this Callback URL and the same Verify token as <code>WHATSAPP_VERIFY_TOKEN</code>, then subscribe to the <strong>messages</strong> field.</p>
                    <div class="copy-field"><input class="form-control form-control-sm" id="wa_webhook" value="{{ $webhookUrl }}" readonly aria-label="Webhook callback URL"><button class="btn btn-outline-secondary btn-sm" type="button" data-copy-target="wa_webhook" data-copy-label="Copy">Copy</button></div>
                    <p>Copy the <strong>App Secret</strong> (App settings → Basic) into <code>WHATSAPP_APP_SECRET</code> in .env and run <code>php artisan config:cache</code>. Each reminder then shows Delivered / Read and whether Meta charged for it.</p>
                    @unless($webhookReady)<p class="form-text text-warning-emphasis mb-0">Not set: WHATSAPP_APP_SECRET or WHATSAPP_VERIFY_TOKEN is empty, so status updates are refused.</p>@endunless
                </li>
                <li @class(['is-done' => $analyticsConfigured])>
                    <h3>Show spend</h3>
                    <p class="mb-0">Put the <strong>WhatsApp Business Account ID</strong> (WhatsApp Manager → Account tools / API setup) into <code>WHATSAPP_BUSINESS_ACCOUNT_ID</code>. The token needs the <code>whatsapp_business_management</code> permission. Then open <em>Delivery &amp; spend</em> from Settings and use <em>Refresh spend from Meta</em>.</p>
                </li>
                <li>
                    <h3>Switch automatic reminders on</h3>
                    <p class="mb-0">Turn on <a href="{{ route('settings.index') }}#whatsapp-settings-heading">Automatic fee reminders</a> in Settings. The server cron <code>php artisan schedule:run</code> must run every minute; reminders go out daily at 10:00.</p>
                </li>
            </ol>
        </div>
    </section>
    <section class="panel tw:self-start" aria-labelledby="wa-settings">
        <div class="panel-heading"><h2 id="wa-settings">Template settings (institute default)</h2></div>
        <form method="post" action="{{ route('whatsapp.settings') }}" class="row g-3 pad-panel">
            @csrf @method('PUT')
            <div class="col-12">
                <label class="form-label" for="template">Template name</label>
                <input class="form-control" id="template" name="template" value="{{ old('template', $settings['template']) }}" required>
                <div class="form-text">Exactly as approved in Meta.</div>
            </div>
            <div class="col-12">
                <label class="form-label" for="language">Template language</label>
                <input class="form-control" id="language" name="language" value="{{ old('language', $settings['language']) }}" required>
                <div class="form-text">e.g. en or en_US.</div>
            </div>
            <div class="col-12">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="on_due_date" name="on_due_date" value="1" @checked(old('on_due_date', $settings['on_due_date']))>
                    <label class="form-check-label" for="on_due_date">Also remind on the due date</label>
                </div>
            </div>
            <div class="col-12"><button class="btn btn-primary">Save template settings</button></div>
            <p class="form-text mb-0">Each unpaid installment gets each automatic reminder once. Failed messages are not retried automatically; resend from Fee Management, where each student's reminder history is shown.</p>
        </form>
    </section>
</div>
@endsection
