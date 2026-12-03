<?php

namespace App\Services\Orders;

use App\Exceptions\ApiException;
use App\Models\Staff;
use App\Services\Attendance\AttendanceService;
use App\Services\PinIdentifier;

/**
 * "Confirm with a card holding F_xxx". The signed-in employee may do the thing if they
 * hold every required permission; otherwise another clocked-in employee who does can
 * confirm it by PIN (the card swipe of the guide). The confirmer is returned so the
 * audit log can name them. The PIN itself is never stored or logged.
 */
class Authorization
{
    /**
     * @param  list<string>  $codes  every one must be held (by the confirmer, taken together)
     * @return Staff|null the confirming employee, or null when the actor holds them all
     */
    public function require(Staff $actor, array $codes, ?string $pin, string $action): ?Staff
    {
        if ($this->holdsAll($actor, $codes)) {
            return null;
        }
        $extra = ['required' => $codes, 'action' => $action, 'authorization_required' => true];

        if ($pin !== null && $pin !== '') {
            $who = app(PinIdentifier::class)->identify($pin);
            if ($who && $who->id !== $actor->id && app(AttendanceService::class)->hasActiveSession($who->id) && $this->holdsAll($who, $codes)) {
                return $who;
            }
            throw new ApiException('That PIN cannot authorise this ('.implode(' + ', $codes).').', 'AUTH_INVALID', 403, $extra);
        }

        throw new ApiException(
            "You don't have permission for this ({$this->label($codes)}). Someone holding it can confirm with their PIN.",
            'FORBIDDEN', 403, $extra
        );
    }

    /**
     * Any one of the codes is enough, held by the actor or by a clocked-in confirmer who types their PIN (closed-order return: F_DCO, or F_STRN / F_REP / F_DP confirmed).
     *
     * @param  list<string>  $codes
     */
    public function requireAny(Staff $actor, array $codes, ?string $pin, string $action): ?Staff
    {
        if (array_intersect($codes, $actor->permissionCodes())) {
            return null;
        }
        $extra = ['required_any' => $codes, 'action' => $action, 'authorization_required' => true];
        if ($pin !== null && $pin !== '') {
            $who = app(PinIdentifier::class)->identify($pin);
            if ($who && $who->id !== $actor->id && app(AttendanceService::class)->hasActiveSession($who->id) && array_intersect($codes, $who->permissionCodes())) {
                return $who;
            }
            throw new ApiException('That PIN cannot authorise this ('.implode(' or ', $codes).').', 'AUTH_INVALID', 403, $extra);
        }

        throw new ApiException("You don't have permission for this (".implode(' or ', $codes).'). Someone holding one of them can confirm with their PIN.', 'FORBIDDEN', 403, $extra);
    }

    /** Confirmation by a manager (for example merging orders that were already sent). */
    public function requireManager(Staff $actor, ?string $pin, string $action): ?Staff
    {
        if ($actor->isManager()) {
            return null;
        }
        $extra = ['required' => ['manager'], 'action' => $action, 'authorization_required' => true];
        if ($pin !== null && $pin !== '') {
            $who = app(PinIdentifier::class)->identify($pin);
            if ($who && $who->isManager() && app(AttendanceService::class)->hasActiveSession($who->id)) {
                return $who;
            }
            throw new ApiException('That PIN does not belong to a manager who is clocked in.', 'AUTH_INVALID', 403, $extra);
        }

        throw new ApiException('A manager must confirm this. Ask them to enter their PIN.', 'FORBIDDEN', 403, $extra);
    }

    /** @param list<string> $codes */
    public function holdsAll(Staff $staff, array $codes): bool
    {
        $held = $staff->permissionCodes();

        return ! array_diff($codes, $held);
    }

    /** @param list<string> $codes */
    private function label(array $codes): string
    {
        return implode(' + ', $codes);
    }
}
