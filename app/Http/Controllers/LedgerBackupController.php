<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ImportLedgerBackupRequest;
use App\Services\LedgerBackupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LedgerBackupController extends Controller
{
    private const int JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    public function export(LedgerBackupService $backupService): StreamedResponse
    {
        $json = json_encode($backupService->export(), self::JSON_FLAGS);

        return response()->streamDownload(
            function () use ($json): void {
                echo $json;
            },
            'elastic-ledger-backup-'.now()->format('Y-m-d').'.json',
            ['Content-Type' => 'application/json'],
        );
    }

    public function import(ImportLedgerBackupRequest $request, LedgerBackupService $backupService): RedirectResponse
    {
        try {
            $payload = json_decode((string) $request->file('backup')?->get(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return back()->withErrors(['backup' => 'That file is not valid JSON.']);
        }

        if (! is_array($payload)) {
            return back()->withErrors(['backup' => 'This file is not an Elastic Ledger backup.']);
        }

        // Keep a copy of the ledger being replaced, in case the wrong file was restored.
        $safetyCopy = 'backups/pre-import-'.now()->format('Y-m-d-His').'.json';
        Storage::disk('local')->put($safetyCopy, json_encode($backupService->export(), self::JSON_FLAGS));

        try {
            $counts = $backupService->import($payload);
        } catch (InvalidArgumentException $exception) {
            Storage::disk('local')->delete($safetyCopy);

            return back()->withErrors(['backup' => $exception->getMessage()]);
        }

        return back()->with('success', sprintf(
            'Backup restored: %d month(s), %d expense(s), %d recurring template(s), %d loan(s). Your previous data was saved to storage/app/private/%s.',
            $counts['salary_incomes'],
            $counts['expenses'],
            $counts['recurring_expenses'],
            $counts['loans'],
            $safetyCopy,
        ));
    }
}
