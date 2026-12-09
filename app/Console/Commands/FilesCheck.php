<?php

namespace App\Console\Commands;

use App\Services\FilesVolume;
use Illuminate\Console\Command;

/**
 * Checks that the file storage folder holds this server's files
 * (FilesVolume): run at the start of the app and the worker container,
 * which then refuse to start rather than serve an empty volume. With Files
 * switched off a problem is only a warning.
 */
class FilesCheck extends Command
{
    protected $signature = 'nexusdav:files-check';

    protected $description = 'Check that the file storage folder holds the files of this server';

    public function handle(FilesVolume $volume): int
    {
        $problem = $volume->problem();

        if ($problem === null) {
            return self::SUCCESS;
        }

        if (! filter_var(config('nexusdav.features.files', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->warn($problem);

            return self::SUCCESS;
        }

        $this->error($problem);

        return self::FAILURE;
    }
}
