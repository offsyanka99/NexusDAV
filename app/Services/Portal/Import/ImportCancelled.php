<?php

namespace App\Services\Portal\Import;

use RuntimeException;

/**
 * The user cancelled a queued import between two batches (PR 83). Items
 * already written stay. This is not a portal refusal: the job catches it
 * and records the import as cancelled.
 */
final class ImportCancelled extends RuntimeException {}
