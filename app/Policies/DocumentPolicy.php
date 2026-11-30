<?php

namespace App\Policies;

use App\Enums\ESignPackStatus;
use App\Models\Document;
use App\Models\ESignPack;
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

    public function download(User $user, Document $document): bool
    {
        return $this->view($user, $document);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('documents.manage');
    }

    public function update(User $user, Document $document): bool
    {
        return $this->manage($user, $document) && ! $this->lockedBySignedPack($document);
    }

    public function delete(User $user, Document $document): bool
    {
        return $this->update($user, $document);
    }

    private function manage(User $user, Document $document): bool
    {
        return $user->hasPermission('documents.manage') && $user->canAccessBrand($document->brand_id);
    }

    private function lockedBySignedPack(Document $document): bool
    {
        return ESignPack::query()
            ->withoutGlobalScopes()
            ->where('status', ESignPackStatus::Signed)
            ->where(function ($query) use ($document): void {
                $query->where('signed_document_id', $document->id)
                    ->orWhere('signature_document_id', $document->id)
                    ->orWhereJsonContains('document_ids', $document->id);
            })
            ->exists();
    }
}
