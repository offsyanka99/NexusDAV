<?php

namespace App\Http\Controllers\Admin;

use App\Services\Backup\Backups;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Streams a backup archive to an admin (the admin panel's authenticated
 * routes). Only a name that Backups gives is served.
 */
class BackupDownloadController
{
    public function __invoke(Request $request, Backups $backups, string $name): BinaryFileResponse
    {
        $path = $backups->path($name);

        abort_if($path === null, 404);

        Log::info('Backup downloaded', ['admin' => $request->user()?->username, 'archive' => $name]);

        return response()->download($path, $name, [
            'Content-Type' => 'application/gzip',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
