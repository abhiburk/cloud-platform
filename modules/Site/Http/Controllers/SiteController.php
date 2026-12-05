<?php

declare(strict_types=1);

namespace Modules\Site\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Site\Application\Legal;
use Modules\Site\Application\SiteInfo;
use Modules\Site\Application\StatusPage;
use Modules\Site\Domain\LegalDocument;
use Modules\Site\Domain\LegalKind;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class SiteController
{
    public function __construct(private SiteInfo $site, private Legal $legal) {}

    /** Branding, theme and legal documents in force; public (the sign-in pages need it). */
    public function show(): JsonResponse
    {
        return new JsonResponse(['data' => $this->site->get()]);
    }

    /** A legal document in force, by its address (terms, privacy, acceptable-use…); public. */
    public function legal(string $slug): JsonResponse
    {
        $kind = LegalKind::fromSlug($slug) ?? throw new NotFoundHttpException;
        $document = LegalDocument::current($kind) ?? throw new NotFoundHttpException;

        return new JsonResponse(['data' => [
            'object' => 'legal_document', 'id' => $document->id, 'kind' => $kind->value, 'slug' => $kind->slug(), 'title' => $document->title,
            'version' => $document->version, 'effective_at' => $document->effective_at->toIso8601ZuluString(),
            'content_html' => $document->safeContent(), 'external_url' => $document->external_url,
        ]]);
    }

    /** Accepts a document that requires acceptance (shown after sign-in when a new version is published). */
    public function accept(Request $request, string $document): JsonResponse
    {
        $user = $request->user();
        $legal = LegalDocument::query()->published()->whereKey($document)->first() ?? throw new NotFoundHttpException;
        if (! $user instanceof User) {
            throw new \LogicException('Route requires a signed-in user.');
        }
        $this->legal->accept($user, $legal, $request);

        return new JsonResponse(['data' => ['pending' => count($this->legal->pending($user))]]);
    }

    /** The public status page: regions, what is under way, what is coming, the last 14 days. */
    public function status(StatusPage $status): JsonResponse
    {
        return new JsonResponse(['data' => $status->get()]);
    }
}
