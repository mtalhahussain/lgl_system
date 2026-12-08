<?php

namespace App\Services;

use App\Models\WhatsappMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Applies Meta "messages" webhook status updates (sent, delivered, read, failed) to the reminder log.
 * Meta retries for days and may deliver out of order, so every update is idempotent and never moves a message backwards.
 */
class WhatsAppStatusService
{
    /** @return int number of status entries that matched one of our messages */
    public function applyPayload(array $payload): int
    {
        $matched = 0;
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }
                foreach ((array) ($change['value']['statuses'] ?? []) as $status) {
                    if (is_array($status) && $this->apply($status)) {
                        $matched++;
                    }
                }
            }
        }

        return $matched;
    }

    public function apply(array $status): bool
    {
        $id = $status['id'] ?? null;
        $state = $status['status'] ?? null;
        if (! is_string($id) || $id === '' || strlen($id) > 255 || ! is_string($state)) {
            return false;
        }

        return DB::transaction(function () use ($id, $state, $status) {
            $message = WhatsappMessage::where('provider_message_id', $id)->lockForUpdate()->first();
            if (! $message) {
                return false;   // Not one of ours (or sent by another app on the same number).
            }
            $time = is_numeric($status['timestamp'] ?? null) ? Carbon::createFromTimestamp((int) $status['timestamp']) : now();
            $changes = [];
            if ($state === 'delivered' || $state === 'read') {
                $changes['delivered_at'] = $message->delivered_at ?? $time;
            }
            if ($state === 'read') {
                $changes['read_at'] = $message->read_at ?? $time;
            }
            $rank = WhatsappMessage::STATUS_RANK;
            if (isset($rank[$state]) && $rank[$state] > ($rank[$message->status] ?? 0)) {
                $changes['status'] = $state;
                if ($state === 'failed') {
                    $changes['error'] = mb_substr($this->errorText($status), 0, 1000);
                }
            }
            $pricing = is_array($status['pricing'] ?? null) ? $status['pricing'] : [];
            foreach (['category' => 'pricing_category', 'type' => 'pricing_type'] as $key => $column) {
                if (is_string($pricing[$key] ?? null) && $pricing[$key] !== '') {
                    $changes[$column] = mb_substr($pricing[$key], 0, 40);
                }
            }
            $message->fill($changes);
            if ($message->isDirty()) {
                $message->save();
            }

            return true;
        });
    }

    private function errorText(array $status): string
    {
        $error = is_array($status['errors'][0] ?? null) ? $status['errors'][0] : [];
        $text = trim(($error['code'] ?? '').' '.($error['title'] ?? $error['message'] ?? 'Not delivered'));
        $details = $error['error_data']['details'] ?? null;

        return 'Meta: '.$text.(is_string($details) && $details !== '' && $details !== ($error['title'] ?? null) ? ' — '.$details : '');
    }
}
