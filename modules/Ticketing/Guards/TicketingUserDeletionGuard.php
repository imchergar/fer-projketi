<?php

namespace Modules\Ticketing\Guards;

use App\Models\User;
use App\Modules\Contracts\UserDeletionGuard;

/**
 * Objects to deleting a CRM user who has ever placed an order here. A
 * fiscalized order is a real tax/accounting record with a statutory
 * retention period (see README "Assumptions and intentionally open
 * questions") - one that can't be honoured by a user row that no longer
 * exists to be attributed to. Rather than try to special-case "has an
 * unfiscalized order" (fine to lose) versus "has a fiscalized one" (the
 * one that actually matters), this objects to any order at all - the
 * simplest rule that can't accidentally let a fiscal record go orphaned,
 * and the user already ends up soft-deleted either way if no module
 * objects (see UserController::destroy()), so this is only ever the
 * difference between "gone" and "kept, hidden".
 */
class TicketingUserDeletionGuard implements UserDeletionGuard
{
    public function review(User $user): ?string
    {
        if (! $user->ticketingOrders()->exists()) {
            return null;
        }

        return 'Korisnik ima narudžbe u modulu Ticketing (moguće fiskalizirane, s pripadajućim zakonskim rokom čuvanja) koje se moraju zadržati - korisnika nije moguće obrisati.';
    }
}
