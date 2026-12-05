<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Filament\Support\AdminSearch;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * The admin's search modal (the top bar's "Search…" or ⌘K / Ctrl K): suggests pages of the menu before anything is
 * typed, then finds records and pages through AdminSearch (only what this staff member may see).
 */
final class CommandPalette extends Component
{
    public string $query = '';

    public function render(): View
    {
        return view('livewire.command-palette', ['groups' => $this->groups()]);
    }

    /** @return array<string, list<array{title: string, url: string, details: string}>> */
    private function groups(): array
    {
        $search = app(AdminSearch::class);
        $query = trim($this->query);
        /** @var array<string, iterable<mixed>> $categories */
        $categories = $query === '' ? ['Go to' => $search->pages('')] : ($search->getResults($query)?->getCategories()->all() ?? []);
        $groups = [];
        foreach ($categories as $label => $results) {
            foreach ($results as $result) {
                if (! $result instanceof GlobalSearchResult) {
                    continue;
                }
                $details = [];
                foreach ($result->details as $key => $value) {
                    $details[] = "{$key}: {$value}";
                }
                $groups[(string) $label][] = ['title' => $result->title instanceof Htmlable ? strip_tags($result->title->toHtml()) : $result->title,
                    'url' => $result->url, 'details' => implode(' · ', $details)];
            }
        }

        return $groups;
    }
}
