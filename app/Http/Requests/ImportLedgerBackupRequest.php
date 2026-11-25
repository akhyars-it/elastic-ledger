<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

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
            'backup' => ['required', 'file', 'extensions:json', 'mimetypes:application/json,text/plain', 'max:20480'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'backup.extensions' => 'Choose an Elastic Ledger .json backup file.',
            'backup.mimetypes' => 'Choose an Elastic Ledger .json backup file.',
        ];
    }
}
