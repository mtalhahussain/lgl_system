<?php

namespace App\Biometric;

use App\Models\BiometricDevice;
use App\Models\BiometricDeviceUser;
use App\Models\Scopes\BranchScope;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps biometric_device_users (what each machine should hold) in step with active Students and Teachers.
 * The institute-PC bridge reads pending rows and applies them to the machines over ISAPI.
 * Machines are branch-specific: a person is held only by machines of their branches (Students and Staff:
 * home branch; Teachers: home branch and branches they teach in). Employee No. stays unique institute-wide.
 * Machines are always read without the browser's branch filter: the branch comes from the machine record.
 */
class MachineUserSync
{
    private const FIELDS = ['name', 'device_employee_no', 'is_active', 'role', 'branch_id'];

    private static ?bool $ready = null;

    public function __construct(private BiometricCode $codes) {}

    /** Called from User created/updated events. */
    public function userChanged(User $user, bool $created): void
    {
        if (! $this->ready() || (! $created && ! $user->wasChanged(self::FIELDS))) {
            return;
        }
        $devices = $this->devices()->where('is_active', true)->orderBy('id')->get();
        if ($devices->isEmpty()) {
            return;
        }
        $previous = $created ? null : $user->getOriginal('device_employee_no');
        if ($this->eligible($user)) {
            $this->codes->ensure($user);
        }
        $branches = $this->branchesOf($user);
        DB::transaction(function () use ($user, $previous, $devices, $branches) {
            foreach ($devices as $device) {
                if ($previous && $previous !== $user->device_employee_no) {
                    $this->queue($device, $previous, $user, 'delete');
                }
                if ($user->device_employee_no) {
                    $this->queue($device, $user->device_employee_no, $user, $this->belongs($user, $device, $branches) ? 'upsert' : 'delete');
                }
            }
        });
    }

    /** After a teacher's branches change: add to machines of new branches, remove from machines of dropped ones. */
    public function branchesChanged(User $user): void
    {
        if (! $this->ready() || ! $user->device_employee_no) {
            return;
        }
        $branches = $this->branchesOf($user);
        DB::transaction(function () use ($user, $branches) {
            foreach ($this->devices()->where('is_active', true)->orderBy('id')->get() as $device) {
                $this->queue($device, $user->device_employee_no, $user, $this->belongs($user, $device, $branches) ? 'upsert' : 'delete');
            }
        });
    }

    /** Branch ids whose machines should hold this person. */
    public function branchesOf(User $user): array
    {
        $ids = $user->branch_id ? [(int) $user->branch_id] : [];
        if ($user->role === 'teacher' && $user->exists) {
            $ids = [...$ids, ...DB::table('branch_user')->where('user_id', $user->id)->pluck('branch_id')->map(fn ($id) => (int) $id)->all()];
        }

        return array_values(array_unique($ids));
    }

    private function belongs(User $user, BiometricDevice $device, array $branches): bool
    {
        // A machine without a branch (legacy) serves everyone.
        return $this->eligible($user) && (! $device->branch_id || in_array((int) $device->branch_id, $branches, true));
    }

    private function devices()
    {
        return BiometricDevice::withoutGlobalScope(BranchScope::class);
    }

    /** Numbers every active Student/Teacher who has none and queues them all to one machine. */
    public function queueAll(BiometricDevice $device): int
    {
        $count = 0;
        User::withoutGlobalScope(BranchScope::class)->whereIn('role', ['student', ...User::PAID_ROLES])->where('is_active', true)
            ->when($device->branch_id, fn ($query) => (new User)->applyBranchScope($query, (int) $device->branch_id))
            ->orderBy('id')
            ->each(function (User $user) use ($device, &$count) {
                $this->codes->ensure($user);
                $this->queue($device, $user->device_employee_no, $user, 'upsert');
                $count++;
            });

        return $count;
    }

    /** Re-send one person to every active machine (per-user analogue of queueAll). */
    public function resyncUser(User $user): void
    {
        if (! $this->ready() || ! $this->devices()->where('is_active', true)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['machine' => 'No active attendance machine configured. Add a machine before sending this person.']);
        }
        if ($this->eligible($user)) {
            $this->codes->ensure($user);
        }
        DB::transaction(function () use ($user) {
            $activeIds = $this->devices()->where('is_active', true)->orderBy('id')->pluck('id');
            // Force a resend even when a row is already synced.
            BiometricDeviceUser::where('user_id', $user->id)->whereIn('biometric_device_id', $activeIds)->get()
                ->each(fn (BiometricDeviceUser $row) => $row->forceFill(['status' => 'pending', 'attempts' => 0, 'last_error' => null, 'version' => $row->version + 1])->save());
            if (! $user->device_employee_no) {
                return;
            }
            $branches = $this->branchesOf($user);
            foreach ($this->devices()->whereIn('id', $activeIds)->orderBy('id')->get() as $device) {
                $this->queue($device, $user->device_employee_no, $user, $this->belongs($user, $device, $branches) ? 'upsert' : 'delete');
            }
        });
    }

    private function eligible(User $user): bool
    {
        return $user->is_active && in_array($user->role, ['student', ...User::PAID_ROLES], true);
    }

    private function queue(BiometricDevice $device, string $employeeNo, User $user, string $action): void
    {
        $row = BiometricDeviceUser::lockForUpdate()->firstOrNew(['biometric_device_id' => $device->id, 'employee_no' => $employeeNo]);
        $name = mb_substr($user->name, 0, 32);
        // Nothing to send: already removed, or the machine already has this exact user.
        if (! $row->exists && $action === 'delete') {
            return;
        }
        if ($row->exists && $row->action === $action && $row->name === $name && $row->user_id === $user->id && $row->status === 'synced') {
            return;
        }
        if ($row->action !== $action || $row->user_id !== $user->id) {
            $row->synced_at = null;
        }
        $row->fill(['user_id' => $user->id, 'name' => $name, 'action' => $action, 'status' => 'pending', 'attempts' => 0, 'last_error' => null]);
        $row->version = $row->exists ? $row->version + 1 : 1;
        $row->save();
    }

    private function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('biometric_device_users');
    }

    /** Tests run migrations per case; forget the cached table check. */
    public static function forgetReady(): void
    {
        self::$ready = null;
    }
}
