<?php

declare(strict_types=1);

namespace Modules\Support\Application;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Support\Domain\HelpArticle;
use Modules\Support\Domain\HelpTopic;

/** Help guides for customers (docs/SUPPORT.md §4): published ones only, searched by words in the title, summary and text. */
final class HelpGuides
{
    /** @return list<array<string, mixed>> topics with how many published guides each has (empty ones left out) */
    public function topics(): array
    {
        return array_values(HelpTopic::query()->withCount(['articles' => fn (Builder $query) => $query->where('is_published', true)])->orderBy('sort')->orderBy('name')->get()
            ->filter(fn (HelpTopic $t): bool => (int) $t->getAttribute('articles_count') > 0)
            ->map(fn (HelpTopic $t): array => ['slug' => $t->slug, 'name' => $t->name, 'description' => $t->description, 'count' => (int) $t->getAttribute('articles_count')])->all());
    }

    /**
     * Published guides: of one topic, matching words, or suggested for a ticket category; best match first.
     *
     * @return Collection<int, HelpArticle>
     */
    public function find(?string $topic, ?string $query, ?string $category, int $limit = 20): Collection
    {
        $words = array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim((string) $query))) ?: [], static fn (string $w): bool => mb_strlen($w) >= 2));
        $like = static fn (string $w): string => '%'.addcslashes($w, '%_\\').'%';

        $q = HelpArticle::query()->with('topic')->where('is_published', true)
            ->when($topic !== null, fn (Builder $b) => $b->whereHas('topic', fn (Builder $t) => $t->where('slug', $topic)))
            ->when($category !== null, fn (Builder $b) => $b->whereHas('topic', fn (Builder $t) => $t->where('ticket_category', $category)));
        // Every word somewhere; a word in the title ranks it first.
        foreach ($words as $w) {
            $q->where(fn (Builder $b) => $b->where('title', 'ilike', $like($w))->orWhere('summary', 'ilike', $like($w))->orWhere('body', 'ilike', $like($w)));
        }
        if ($words !== []) {
            $q->orderByRaw('CASE WHEN title ILIKE ? THEN 0 ELSE 1 END', [$like($words[0])]);
        }

        return $q->orderBy('sort')->orderBy('title')->limit($limit)->get();
    }

    /** @return array<string, mixed> */
    public static function summary(HelpArticle $a): array
    {
        return ['slug' => $a->slug, 'title' => $a->title, 'summary' => $a->summary, 'topic' => ['slug' => $a->topic->slug, 'name' => $a->topic->name],
            'updated_at' => $a->updated_at->toIso8601ZuluString()];
    }

    /** @return array<string, mixed> */
    public static function full(HelpArticle $a): array
    {
        $related = HelpArticle::query()->with('topic')->where('is_published', true)->where('topic_id', $a->topic_id)->whereKeyNot($a->id)->orderBy('sort')->limit(5)->get();

        return [...self::summary($a), 'html' => $a->html(), 'ticket_category' => $a->topic->ticket_category,
            'related' => array_values($related->map(fn (HelpArticle $r): array => self::summary($r))->all())];
    }
}
