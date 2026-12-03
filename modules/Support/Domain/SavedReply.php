<?php

declare(strict_types=1);

namespace Modules\Support\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A reply staff use often, picked when answering a ticket; `{{name}}` becomes the customer's first name.
 *
 * @property string $id
 * @property string $title
 * @property string $body
 */
class SavedReply extends Model
{
    use HasUuids;

    protected $table = 'support_saved_replies';

    protected $guarded = ['id'];
}
