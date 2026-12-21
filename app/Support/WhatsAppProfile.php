<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\BranchWhatsAppSetting;
use App\Models\Setting;

/**
 * The WhatsApp account and reminder schedule that apply to one branch (or the institute default).
 *
 * Account: "institute" uses WHATSAPP_* from .env; "branch" uses another branch's own account (only a
 * branch in "own" mode can be shared, so sharing never chains); "own" uses the branch's own phone number
 * id with its token from WHATSAPP_BRANCH_TOKENS (else WHATSAPP_TOKEN). Schedule values left blank on a
 * branch fall back to the institute settings.
 */
final class WhatsAppProfile
{
    private function __construct(
        public readonly ?int $branchId,
        /** Branch that owns the account in use; null = institute (.env) account. */
        public readonly ?int $accountBranchId,
        public readonly string $source,
        public readonly ?string $sharedFrom,
        public readonly string $token,
        public readonly string $phoneNumberId,
        public readonly string $businessAccountId,
        public readonly string $appSecret,
        public readonly bool $ownToken,
        public readonly string $number,
        public readonly string $template,
        public readonly string $language,
        public readonly bool $enabled,
        public readonly int $daysBefore,
        public readonly bool $onDueDate,
    ) {}

    public static function institute(): self
    {
        $defaults = self::instituteSchedule();

        return new self(null, null, 'institute', null, (string) config('whatsapp.token'), (string) config('whatsapp.phone_number_id'),
            (string) config('whatsapp.business_account_id'), (string) config('whatsapp.app_secret'), false,
            (string) Setting::get('whatsapp_number', ''), $defaults['template'], $defaults['language'],
            $defaults['enabled'], $defaults['days_before'], $defaults['on_due_date']);
    }

    public static function forBranch(?int $branchId): self
    {
        $row = $branchId ? BranchWhatsAppSetting::where('branch_id', $branchId)->first() : null;
        if (! $row) {
            return $branchId ? self::withBranch(self::institute(), $branchId, null) : self::institute();
        }
        $account = match ($row->mode) {
            'own' => $row,
            'branch' => BranchWhatsAppSetting::where('branch_id', $row->source_branch_id)->where('mode', 'own')->first(),
            default => null,
        };

        return self::withBranch($account ? self::ownAccount($account) : self::institute(), $branchId, $row,
            $row->mode === 'branch' && $account ? Branch::whereKey($account->branch_id)->value('name') : null);
    }

    /** The account of a branch in "own" mode, with the institute schedule (the caller applies the branch's own). */
    private static function ownAccount(BranchWhatsAppSetting $row): self
    {
        $defaults = self::instituteSchedule();
        $code = strtoupper((string) Branch::whereKey($row->branch_id)->value('code'));
        $tokens = (array) config('whatsapp.branch_tokens', []);
        $secrets = (array) config('whatsapp.branch_app_secrets', []);

        return new self($row->branch_id, (int) $row->branch_id, 'own', null,
            (string) ($tokens[$code] ?? config('whatsapp.token')), (string) $row->phone_number_id, (string) $row->business_account_id,
            (string) ($secrets[$code] ?? config('whatsapp.app_secret')), isset($tokens[$code]),
            (string) $row->display_number, $row->template_name ?: $defaults['template'], $row->template_language ?: $defaults['language'],
            $defaults['enabled'], $defaults['days_before'], $defaults['on_due_date']);
    }

    private static function withBranch(self $account, int $branchId, ?BranchWhatsAppSetting $row, ?string $sharedFrom = null): self
    {
        $source = match (true) {
            $account->accountBranchId === null => 'institute',
            $account->accountBranchId === $branchId => 'own',
            default => 'branch',
        };

        return new self($branchId, $account->accountBranchId, $source, $sharedFrom, $account->token, $account->phoneNumberId,
            $account->businessAccountId, $account->appSecret, $account->ownToken, $account->number, $account->template, $account->language,
            $row?->reminders_enabled ?? $account->enabled,
            $row?->days_before !== null ? max(0, min(30, (int) $row->days_before)) : $account->daysBefore,
            $row?->send_on_due_date ?? $account->onDueDate);
    }

    /** @return array{enabled: bool, days_before: int, on_due_date: bool, template: string, language: string} */
    private static function instituteSchedule(): array
    {
        return [
            'enabled' => Setting::get('whatsapp_reminders_enabled', '0') === '1',
            'days_before' => max(0, min(30, (int) Setting::get('whatsapp_days_before', 3))),
            'on_due_date' => Setting::get('whatsapp_send_on_due_date', '1') === '1',
            'template' => (string) Setting::get('whatsapp_template_name', 'fee_reminder'),
            'language' => (string) Setting::get('whatsapp_template_language', 'en'),
        ];
    }

    public function configured(): bool
    {
        return $this->token !== '' && $this->phoneNumberId !== '';
    }

    public function analyticsConfigured(): bool
    {
        return $this->token !== '' && $this->businessAccountId !== '';
    }

    /** Settings key holding when this account's spend was last read from Meta. */
    public function costsSyncKey(): string
    {
        return $this->accountBranchId === null ? 'whatsapp_costs_synced_at' : 'whatsapp_costs_synced_at_b'.$this->accountBranchId;
    }

    /** Human label of the account in use, e.g. "Institute account" or "Islamabad's account". */
    public function accountLabel(): string
    {
        return match ($this->source) {
            'institute' => 'Institute account',
            'own' => 'Own account',
            default => ($this->sharedFrom ?? 'Another branch')."'s account",
        };
    }

    /** Institute account plus every branch's own account, once each (for spend sync). @return array<int, self> */
    public static function accounts(): array
    {
        $profiles = [self::institute()];
        foreach (BranchWhatsAppSetting::where('mode', 'own')->orderBy('branch_id')->get() as $row) {
            $profiles[] = self::ownAccount($row);
        }

        return $profiles;
    }

    /** All app secrets that may sign Meta webhooks (institute plus branch accounts). @return array<int, string> */
    public static function webhookSecrets(): array
    {
        return array_values(array_filter(array_unique(array_merge([(string) config('whatsapp.app_secret')],
            array_map('strval', (array) config('whatsapp.branch_app_secrets', [])))), fn ($secret) => $secret !== ''));
    }

    /** @return array<int, string> */
    public static function verifyTokens(): array
    {
        $tokens = array_merge([config('whatsapp.verify_token')], array_values((array) config('whatsapp.branch_verify_tokens', [])));

        return array_values(array_filter($tokens, fn ($token) => is_string($token) && $token !== ''));
    }
}
