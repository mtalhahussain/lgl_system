<?php

namespace App\Support;

use App\Exceptions\BranchSelectionRequired;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * The branch the signed-in web user is working in, resolved once per request by
 * ApplyBranchContext. Admin picks it in the top bar (kept in the session; null
 * means All branches, view only). Staff, Teachers and Students are fixed to
 * their home branch. Outside a web request (CLI, queue, webhooks) nothing is
 * resolved: records then derive their branch from trusted linked records only.
 */
class BranchContext
{
    public const SESSION_KEY = 'branch_context';

    public const ALL = 'all';

    public const FIELD = '_branch';

    public const HEADER = 'X-Branch-Context';

    private bool $resolved = false;

    private ?User $user = null;

    private ?int $branchId = null;

    private ?Collection $activeBranches = null;

    /** Resolve for the signed-in user. Returns a warning when a remembered branch is no longer usable. */
    public function resolve(?User $user, ?Session $session): ?string
    {
        $this->resolved = true;
        $this->user = $user;
        $this->branchId = null;
        $this->activeBranches = null;
        if (! $user) {
            return null;
        }
        if (! $user->isAdmin()) {
            $this->branchId = $user->branch_id ?? Branch::defaultId();

            return null;
        }

        $active = $this->activeBranches();
        $chosen = $session?->get(self::SESSION_KEY);
        $warning = null;
        if (is_int($chosen) || ctype_digit((string) $chosen)) {
            if ($active->has((int) $chosen)) {
                $this->branchId = (int) $chosen;

                return null;
            }
            $session?->forget(self::SESSION_KEY);
            $warning = 'The branch you were working in is no longer active. Showing all branches.';
        }
        // A single active branch needs no choice; with several, the default is All branches (view only).
        $this->branchId = $active->count() === 1 ? (int) $active->keys()->first() : null;

        return $warning;
    }

    public function reset(): void
    {
        $this->resolved = false;
        $this->user = null;
        $this->branchId = null;
        $this->activeBranches = null;
    }

    public function isResolved(): bool
    {
        return $this->resolved && $this->user !== null;
    }

    /** Current branch id; null means All branches (Admin) or no web user. */
    public function id(): ?int
    {
        return $this->branchId;
    }

    /** Branch that limits queries: Admin with a specific branch or Staff; never Teachers, Students or All branches. */
    public function scopeId(): ?int
    {
        return $this->isResolved() && $this->user->actsAsAdmin() ? $this->branchId : null;
    }

    public function isAll(): bool
    {
        return $this->isResolved() && $this->branchId === null;
    }

    public function branch(): ?Branch
    {
        return $this->branchId ? Branch::find($this->branchId) : null;
    }

    public function label(): string
    {
        return $this->branchId ? self::labelFor($this->branchId) : 'All branches';
    }

    /** Admin may switch; others are fixed to their branch. */
    public function canSwitch(): bool
    {
        return (bool) $this->user?->isAdmin();
    }

    /** Active branches by id, in name order. */
    public function activeBranches(): Collection
    {
        return $this->activeBranches ??= Branch::active()->orderBy('name')->get()->keyBy('id');
    }

    public function showsAllOption(): bool
    {
        return $this->canSwitch() && $this->activeBranches()->count() > 1;
    }

    /** Fingerprint of the context a page was rendered in; forms send it back so a stale tab cannot save into another branch. */
    public function token(): ?string
    {
        if (! $this->isResolved() || ! ($this->user->actsAsAdmin())) {
            return null;
        }

        return $this->branchId ? 'b'.$this->branchId : self::ALL;
    }

    /** Hidden form field with the current token (empty when no Admin/Staff context). */
    public function formField(): HtmlString
    {
        $token = $this->token();

        return new HtmlString($token === null ? '' : '<input type="hidden" name="'.self::FIELD.'" value="'.e($token).'">');
    }

    public static function labelForToken(string $token): string
    {
        $id = str_starts_with($token, 'b') ? (int) substr($token, 1) : 0;

        return $id ? self::labelFor($id) : 'All branches';
    }

    public static function labelFor(int $id): string
    {
        $branch = Branch::find($id);

        return $branch ? $branch->name.' ('.$branch->code.')' : 'a removed branch';
    }

    /**
     * Branch for a new record that has no trusted linked record. In All branches
     * mode there is no safe answer, so creation is refused.
     */
    public function branchForNewRecord(): ?int
    {
        if (! $this->isResolved()) {
            return null;
        }
        if ($this->branchId === null) {
            throw new BranchSelectionRequired;
        }

        return $this->branchId;
    }
}
