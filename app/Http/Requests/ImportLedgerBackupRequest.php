<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A backup arrives either as an uploaded file or as pasted JSON text. The file's
 * extension and MIME type are not checked: Android pickers often report JSON as
 * application/octet-stream or drop the extension, and the contents are parsed and
 * validated strictly anyway.
 */
class ImportLedgerBackupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'backup' => ['required_without:backup_json', 'nullable', 'file', 'max:20480'],
            'backup_json' => ['required_without:backup', 'nullable', 'string', 'max:20971520'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'backup.required_without' => 'Choose a backup file or paste the backup JSON.',
            'backup_json.required_without' => 'Choose a backup file or paste the backup JSON.',
            'backup.max' => 'That backup is larger than 20 MB.',
            'backup_json.max' => 'That backup is larger than 20 MB.',
        ];
    }

    /**
     * The raw backup text, from the uploaded file or the pasted JSON.
     */
    public function backupContents(): string
    {
        $file = $this->file('backup');

        if ($file !== null) {
            return (string) $file->get();
        }

        return (string) $this->input('backup_json', '');
    }
}
