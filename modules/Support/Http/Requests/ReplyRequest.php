<?php

declare(strict_types=1);

namespace Modules\Support\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/** A reply on a ticket, with up to five files. */
final class ReplyRequest extends FormRequest
{
    /** Screenshots, logs and documents: no executables, 10 MB each. */
    public const string MIMES = 'png,jpg,jpeg,gif,webp,pdf,txt,log,csv,json,zip';

    /** @return array<string, mixed> */
    public static function fileRules(): array
    {
        return ['files' => ['sometimes', 'array', 'max:5'], 'files.*' => ['file', 'max:10240', 'mimes:'.self::MIMES]];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['body' => ['required', 'string', 'min:1', 'max:10000'], ...self::fileRules()];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['files.*.mimes' => 'Attach screenshots, PDFs, text or log files, or a zip.', 'files.*.max' => 'Each file can be up to 10 MB.', 'files.max' => 'Attach up to 5 files.'];
    }

    /** @return list<UploadedFile> */
    public function attachments(): array
    {
        return array_values(array_filter((array) $this->file('files', []), static fn (mixed $f): bool => $f instanceof UploadedFile));
    }
}
