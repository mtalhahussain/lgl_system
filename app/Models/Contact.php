<?php

namespace App\Models;

use App\Services\WhatsAppService;
use Illuminate\Database\Eloquent\Model;

/** Phone book entry. Shared contacts are visible to Admin (and permitted Staff); private ones only to their creator. */
class Contact extends Model
{
    /** Suggested groups; any other group name may be typed. */
    public const GROUPS = ['Family & relatives', 'Repair & maintenance', 'Vendors & suppliers', 'Utilities', 'Emergency', 'Staff & helpers', 'Other'];

    protected $fillable = ['name', 'phone', 'alt_phone', 'group', 'company', 'notes', 'is_private'];

    protected function casts(): array
    {
        return ['is_private' => 'boolean'];
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeVisibleTo($query, User $user)
    {
        return $query->where(fn ($inner) => $inner->where('is_private', false)->orWhere('created_by', $user->id));
    }

    public function isVisibleTo(User $user): bool
    {
        return ! $this->is_private || (int) $this->created_by === (int) $user->id;
    }

    /** wa.me link for the main number, or null when it is not a valid WhatsApp number. */
    public function whatsappUrl(): ?string
    {
        $number = app(WhatsAppService::class)->normalizePhone($this->phone);

        return $number ? 'https://wa.me/'.$number : null;
    }
}
