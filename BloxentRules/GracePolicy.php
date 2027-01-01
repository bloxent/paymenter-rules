<?php

namespace Paymenter\Extensions\Others\BloxentRules;

use App\Models\User;

/** Days of grace turn servers off and delete them: whoever sets them may also change services. */
class GracePolicy extends RulesPolicy
{
    public function create(User $user): bool
    {
        return parent::create($user) && $user->hasPermission('admin.services.update');
    }
}
