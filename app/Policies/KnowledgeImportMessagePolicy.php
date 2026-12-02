<?php

namespace App\Policies;

use App\Models\KnowledgeImportMessage;
use App\Models\User;

class KnowledgeImportMessagePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === 'admin' && $user->isApproved();
    }

    public function view(User $user, KnowledgeImportMessage $message): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, KnowledgeImportMessage $message): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, KnowledgeImportMessage $message): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
