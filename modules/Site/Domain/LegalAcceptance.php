<?php

declare(strict_types=1);

namespace Modules\Site\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Proof that a user accepted one version of a legal document: when, from which address and browser.
 *
 * @property string $id
 * @property string $user_id
 * @property string $legal_document_id
 * @property CarbonImmutable $accepted_at
 */
class LegalAcceptance extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['accepted_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<LegalDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(LegalDocument::class, 'legal_document_id');
    }
}
