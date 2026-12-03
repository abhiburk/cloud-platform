<?php

declare(strict_types=1);

namespace Modules\Support\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Support\Application\HelpGuides;
use Modules\Support\Domain\HelpArticle;
use Modules\Support\Domain\Ticket;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Help guides for anyone signed in (docs/SUPPORT.md §4): topics, search, one guide. */
final class HelpController
{
    public function __construct(private HelpGuides $guides) {}

    public function topics(): JsonResponse
    {
        return new JsonResponse(['data' => $this->guides->topics()]);
    }

    /** `topic` (slug), `q` (words), `category` (a ticket category: guides suggested for it). */
    public function articles(Request $request): JsonResponse
    {
        $request->validate(['topic' => ['nullable', 'string', 'max:80'], 'q' => ['nullable', 'string', 'max:150'], 'category' => ['nullable', Rule::in(array_keys(Ticket::CATEGORIES))],
            'limit' => ['nullable', 'integer', 'between:1,50']]);
        $found = $this->guides->find($request->filled('topic') ? $request->string('topic')->toString() : null, $request->string('q')->toString() ?: null,
            $request->filled('category') ? $request->string('category')->toString() : null, $request->integer('limit', 20));

        return new JsonResponse(['data' => array_values($found->map(fn (HelpArticle $a): array => HelpGuides::summary($a))->all())]);
    }

    public function article(string $slug): JsonResponse
    {
        $found = HelpArticle::query()->with('topic')->where('is_published', true)->where('slug', $slug)->first() ?? throw new NotFoundHttpException;

        return new JsonResponse(['data' => HelpGuides::full($found)]);
    }
}
