<?php

declare(strict_types=1);

namespace Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Modules\Support\Domain\Ticket;

/** A new ticket: what it is about, how urgent, what happened, and up to five files. */
final class TicketRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'min:4', 'max:150'],
            'category' => ['required', Rule::in(array_keys(Ticket::CATEGORIES))],
            'priority' => ['required', Rule::in(array_keys(Ticket::PRIORITIES))],
            'body' => ['required', 'string', 'min:10', 'max:10000'],
            /** One of the organization's machines. */
            'machine_id' => ['nullable', 'uuid'],
            /** Anything else it is about (an invoice number). */
            'reference' => ['nullable', 'string', 'max:120'],
            ...ReplyRequest::fileRules(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return (new ReplyRequest)->messages();
    }

    /** @return list<UploadedFile> */
    public function attachments(): array
    {
        return array_values(array_filter((array) $this->file('files', []), static fn (mixed $f): bool => $f instanceof UploadedFile));
    }

    /** @return array{subject: string, category: string, priority: string, body: string, machine_id: string|null, reference: string|null} */
    public function ticket(): array
    {
        return ['subject' => trim($this->string('subject')->toString()), 'category' => $this->string('category')->toString(), 'priority' => $this->string('priority')->toString(),
            'body' => trim($this->string('body')->toString()), 'machine_id' => $this->filled('machine_id') ? $this->string('machine_id')->toString() : null,
            'reference' => $this->filled('reference') ? $this->string('reference')->toString() : null];
    }
}
