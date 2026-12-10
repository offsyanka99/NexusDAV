<?php

namespace App\Portal\Files;

use App\Services\Portal\Exceptions\NotFound;
use App\Services\Portal\FileEntry;
use App\Services\Portal\FilePreview;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Vite;

/**
 * View of the Files page (PR 104, 105 and 93): an image, a PDF, a video, a
 * text file or an office document in a dialog, never written.
 */
trait PreviewsFiles
{
    /**
     * The selected file's preview for this request, by its path.
     *
     * @var array{path: string, preview: array{entry: FileEntry, kind: string, type: string, tooLarge: bool}|null}|null
     */
    private ?array $previewed = null;

    abstract public function selectedEntry(): ?FileEntry;

    public function previewAction(): Action
    {
        return Action::make('preview')
            ->label(__('View'))
            ->icon('heroicon-o-eye')
            ->color(fn (): string => ($this->preview()['tooLarge'] ?? false) ? 'gray' : 'primary')
            ->size('sm')
            ->extraAttributes(['class' => 'flex-1'])
            ->visible(fn (): bool => $this->preview() !== null)
            ->disabled(fn (): bool => $this->preview()['tooLarge'] ?? false)
            ->tooltip(fn (): ?string => ($this->preview()['tooLarge'] ?? false) ? __('This file is too large to show here.') : null)
            ->modalHeading(fn (): string => $this->preview()['entry']->name ?? '')
            ->modalWidth(Width::SevenExtraLarge)
            ->modalContent(fn (): View => $this->previewContent())
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions(fn (): array => $this->preview() === null ? [] : [
                Action::make('previewDownload')
                    ->label(__('Download'))
                    ->icon('heroicon-m-arrow-down-tray')
                    ->url(route('filament.portal.files.download', ['path' => $this->preview()['entry']->path])),
            ]);
    }

    /**
     * The selected file's kind for View, read again; null for a folder, a
     * gone file or a file View does not show.
     *
     * @return array{entry: FileEntry, kind: string, type: string, tooLarge: bool}|null
     */
    private function preview(): ?array
    {
        if ($this->previewed !== null && $this->previewed['path'] === $this->selected) {
            return $this->previewed['preview'];
        }

        $entry = $this->selectedEntry();
        $preview = $entry === null ? null : app(FilePreview::class)->of($this->user(), $entry);
        $this->previewed = [
            'path' => (string) $this->selected,
            'preview' => $entry === null || $preview === null ? null : $preview + ['entry' => $entry, 'tooLarge' => FilePreview::tooLarge($preview, (int) $entry->size)],
        ];

        return $this->previewed['preview'];
    }

    private function previewContent(): View
    {
        $preview = $this->preview();
        $text = null;

        if ($preview !== null && $preview['kind'] === FilePreview::TEXT && ! $preview['tooLarge']) {
            try {
                $text = app(FilePreview::class)->text($this->user(), $preview['entry']);
            } catch (NotFound) {
                $preview = null;
            }
        }

        return view('filament.portal.files.preview', [
            'preview' => $preview === null || $preview['tooLarge'] ? null : $preview,
            'url' => $preview === null ? null : route('filament.portal.files.preview', ['path' => $preview['entry']->path]),
            'text' => $text,
            'pdfModule' => $preview !== null && $preview['kind'] === FilePreview::PDF ? Vite::asset('resources/js/portal/pdf.js') : null,
            'officeModule' => $preview !== null && in_array($preview['kind'], [FilePreview::DOCUMENT, FilePreview::SHEET], true) ? Vite::asset('resources/js/portal/office.js') : null,
        ]);
    }
}
