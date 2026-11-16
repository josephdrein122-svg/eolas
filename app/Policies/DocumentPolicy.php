<?php

namespace App\Policies;

use App\Models\Document;
use App\Models\User;

class DocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('documents.view');
    }

    public function view(User $user, Document $document): bool
    {
        return $user->hasPermission('documents.view') && $user->canAccessBrand($document->brand_id);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('documents.manage');
    }
}
