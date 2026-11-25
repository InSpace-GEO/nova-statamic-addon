<?php

use Illuminate\Support\Facades\Route;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use InSpace\NovaStatamic\LayoutRules;

Route::get('nova', function () {
    abort_unless(auth()->user()?->can('configure collections'), 403);
    return view('nova::index', ['collections' => Collection::all()]);
})->name('nova.index');

Route::post('nova/rules', function (Request $request) {
    abort_unless(auth()->user()?->can('configure collections'), 403);
    $data = $request->validate(['entry' => 'required|string', 'field' => 'required|string']);
    $entry = Entry::find($data['entry']);
    abort_unless($entry && auth()->user()->can('edit', $entry), 403);
    $field = $entry->blueprint()->fields()->all()->get($data['field']);
    abort_unless($field && in_array($field->type(), ['text', 'textarea'], true), 422);
    $available = $entry->blueprint()->fields()->all()->filter(fn ($f) => in_array($f->type(), ['text', 'textarea'], true))
        ->mapWithKeys(fn ($f) => [$f->handle() => true])->all();
    try {
        return response()->json(LayoutRules::handle(storage_path('app/private/nova-layouts'),
            [$entry->locale(), $entry->collectionHandle(), $entry->blueprint()->handle(), $entry->id()], $data['field'], $request->all(), $available));
    } catch (InvalidArgumentException $error) {
        abort(422, $error->getMessage());
    }
})->name('nova.rules');

Route::get('nova/preview.js', function () {
    return response()->file(__DIR__ . '/../resources/js/preview.js', ['Content-Type' => 'application/javascript']);
})->name('nova.preview-script');

Route::get('nova/editor.css', fn () => response()->file(__DIR__ . '/../resources/css/editor.css', [
    'Content-Type' => 'text/css',
]))->name('nova.editor-style');

Route::get('nova/mapping-brand.css', fn () => response()->file(__DIR__ . '/../resources/nova/mapping-brand.css', ['Content-Type' => 'text/css']));
Route::get('nova/brand/{brandFile}', function (string $brandFile) {
    $types = ['space-grotesk.ttf' => 'font/ttf', 'inspace-wordmark.svg' => 'image/svg+xml'];
    abort_unless(isset($types[$brandFile]), 404);
    return response()->file(__DIR__ . '/../resources/nova/brand/' . $brandFile, ['Content-Type' => $types[$brandFile]]);
});

Route::post('nova/draft', function (Request $request) {
    abort_unless(auth()->user()?->can('configure collections'), 403);
    $data = $request->validate(['entry' => 'required|string', 'field' => 'required|string', 'value' => 'required|string']);
    return Cache::lock('nova-preview-' . $data['entry'], 30)->block(5, function () use ($data) {
        $entry = Entry::find($data['entry']);
        abort_unless($entry && auth()->user()->can('edit', $entry), 403);
        abort_unless($entry->revisionsEnabled(), 422, 'Enable revisions for this collection.');
        abort_if($entry->hasWorkingCopy(), 409, 'Review the existing working copy first.');
        $field = $entry->blueprint()->fields()->all()->get($data['field']);
        abort_unless($field && in_array($field->type(), ['text', 'textarea'], true), 422);
        $entry->set($field->handle(), $data['value']);
        $revision = $entry->makeWorkingCopy()->user(auth()->id());
        abort_unless($revision->save(), 500, 'Could not save the working copy.');
        return redirect($entry->editUrl());
    });
})->name('nova.draft');
