<?php

declare(strict_types=1);

namespace Modules\Site\Application;

use App\Models\User;
use Illuminate\Http\Request;
use Modules\Site\Domain\LegalAcceptance;
use Modules\Site\Domain\LegalDocument;

/** Who accepted which legal document version, and what a user still has to accept. */
final class Legal
{
    /** At sign-up: the user accepts the terms and privacy policy in force (if any are published). */
    public function acceptAtSignUp(User $user, ?Request $request): void
    {
        foreach (LegalDocument::allCurrent() as $document) {
            if ($document->kind->acceptedAtSignUp()) {
                $this->record($user, $document, $request);
            }
        }
    }

    /** @return list<LegalDocument> documents in force that require acceptance and that this user has not accepted */
    public function pending(User $user): array
    {
        $pending = [];
        foreach (LegalDocument::allCurrent() as $document) {
            if ($document->requires_acceptance && ! LegalAcceptance::query()->where('user_id', $user->id)->where('legal_document_id', $document->id)->exists()) {
                $pending[] = $document;
            }
        }

        return $pending;
    }

    public function accept(User $user, LegalDocument $document, ?Request $request): void
    {
        $this->record($user, $document, $request);
    }

    private function record(User $user, LegalDocument $document, ?Request $request): void
    {
        LegalAcceptance::query()->firstOrCreate(['user_id' => $user->id, 'legal_document_id' => $document->id], [
            'accepted_at' => now(), 'ip_address' => $request?->ip(), 'user_agent' => mb_substr((string) $request?->userAgent(), 0, 500) ?: null,
        ]);
    }
}
