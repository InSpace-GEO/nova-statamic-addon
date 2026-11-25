<?php

use Illuminate\Support\Facades\Route;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

Route::get('nova', function () {
    abort_unless(auth()->user()?->can('configure collections'), 403);
    return view('nova::index', ['collections' => Collection::all()]);
})->name('nova.index');

Route::get('nova/preview.js', function () {
    return response()->file(__DIR__ . '/../resources/js/preview.js', ['Content-Type' => 'application/javascript']);
})->name('nova.preview-script');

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
