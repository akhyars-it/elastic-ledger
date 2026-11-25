<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ImportLedgerBackupRequest;
use App\Services\LedgerBackupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use JsonException;
use Native\Mobile\Facades\System;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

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

    /**
     * Inside the Android app the WebView ignores file downloads, so the backup is
     * written straight into the phone's shared Downloads folder instead.
     */
    public function saveToDevice(LedgerBackupService $backupService): RedirectResponse
    {
        abort_unless(System::isAndroid(), 404);

        $fileName = 'elastic-ledger-backup-'.now()->format('Y-m-d-His').'.json';

        try {
            Storage::disk('android_downloads')->put($fileName, json_encode($backupService->export(), self::JSON_FLAGS));
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors([
                'export' => 'The backup could not be saved to Downloads on this phone. Use "Copy backup JSON" instead.',
            ]);
        }

        return back()->with('success', "Backup saved to your phone's Downloads folder as {$fileName}.");
    }

    public function import(ImportLedgerBackupRequest $request, LedgerBackupService $backupService): RedirectResponse
    {
        try {
            $payload = json_decode($request->backupContents(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return back()->withErrors([
                'backup' => $request->hasFile('backup') ? 'That file is not valid JSON.' : 'The pasted text is not valid JSON.',
            ]);
        }

        if (! is_array($payload)) {
            return back()->withErrors(['backup' => 'This is not an Elastic Ledger backup.']);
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
