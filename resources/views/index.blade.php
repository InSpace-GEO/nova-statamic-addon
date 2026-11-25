@extends('statamic::layout')
@section('title', 'NOVA field mapping')
@section('content')
<link rel="stylesheet" href="{{ cp_route('nova.editor-style') }}">
<div class="nova-publishing-app" data-nova-wizard>
  <header class="nova-brand-header"><span class="nova-wordmark" role="img" aria-label="InSpace"></span><div class="nova-brand-product"><span class="nova-brand-title">NOVA Publishing</span><span class="nova-brand-caption">Statamic</span></div></header>
  <h2 class="nova-layout-title">Layout setup</h2>
  <nav class="nova-steps" aria-label="Layout setup steps" hidden>
    <button type="button" data-step="1">1. Destination &amp; approach</button>
    <button type="button" data-step="2">2. Choose a design</button>
    <button type="button" data-step="3">3. Content rules</button>
  </nav>
  <section data-destination hidden class="nova-destination">
    <h3>Destination &amp; approach</h3><p>Choose where the content belongs. A static template uses the fields of an existing page or entry.</p>
    <label class="nova-type">NOVA content type<select data-type><option value="service">Service</option><option value="informative">Informative</option><option value="category">Category</option></select></label>
    <div class="nova-choices"></div>
  </section>
@forelse ($collections->sortByDesc(fn ($collection) => $collection->revisionsEnabled()) as $collection)
@foreach ($collection->entryBlueprints() as $blueprint)
@php
    $fields = $blueprint->fields()->all();
    $editable = $fields->filter(fn ($f) => in_array($f->type(), ['text', 'textarea'], true));
@endphp
<section class="nova-editor">
  <header class="nova-head"><h2>{{ $collection->title() }} · {{ $blueprint->title() }}</h2></header>
  @if ($collection->revisionsEnabled() && $editable->isNotEmpty())
    <form method="post" action="{{ cp_route('nova.draft') }}" data-nova-preview class="nova-workspace" data-rule-url="{{ cp_route('nova.rules') }}">
      @csrf
      <div class="nova-controls">
        <label>Example entry<select name="entry" required>
        @foreach ($collection->queryEntries()->where('blueprint', $blueprint->handle())->limit(100)->get() as $entry)
          <option value="{{ $entry->id() }}" data-url="{{ $entry->url() }}" data-working-copy="{{ $entry->hasWorkingCopy() ? $entry->editUrl() : '' }}">{{ $entry->get('title') ?: $entry->slug() }}</option>
        @endforeach
        </select></label>
        <label>Destination field<select name="field" required>
        @foreach ($editable as $field)<option value="{{ $field->handle() }}">{{ $field->display() }}</option>@endforeach
        </select></label>
        <div class="nova-rules">
          <fieldset data-rule-inputs disabled>
            <label>What type of content should go in this field?<select name="purpose"></select></label>
            <label hidden>Name this custom purpose<input type="text" name="customPurpose" maxlength="160"></label>
            <details data-guidance><summary>Extra Field Context</summary><label>Field guidance<textarea name="instructions" maxlength="1000"></textarea></label></details>
            <details><summary>SEO metadata</summary><p>Choose which metadata fields NOVA should fill. Deselect a field to keep its existing value.</p><div data-seo-fields></div></details>
          </fieldset>
          <div class="nova-rule-actions"><button type="button" class="nova-button nova-button-primary" data-save-layout disabled>Save layout</button><button type="button" class="nova-button-text" data-reload-rule hidden>Reload layout</button></div>
          <p class="nova-help" data-rule-status role="status"></p>
        </div><label>Test copy<textarea name="value" placeholder="Write the replacement text…" required></textarea></label>
        <p class="nova-help" data-existing hidden>This entry already has a working copy. <a style="text-decoration:underline" href="#">Open it in Statamic</a> to review or discard it.</p>
        <button class="nova-save" type="submit">Create preview draft</button>
      </div>
      <div class="nova-preview">
  <div class="nova-toolbar"><h3>Page preview</h3>
    <div class="nova-switch" role="group" aria-label="Preview version">
      <button type="button" data-version="original" aria-pressed="false">Original</button>
      <button type="button" data-version="proposed" aria-pressed="true">Proposed</button>
    </div>
  </div>
  <iframe title="Selected page preview" sandbox="allow-same-origin"></iframe>
  <p class="nova-status" role="status"></p>
</div>
    </form>
  @else
    <p class="nova-controls">{{ $collection->revisionsEnabled() ? 'This blueprint has no supported text fields.' : 'Enable collection revisions to create review drafts here.' }}</p>
  @endif
  <details><summary>Field inventory ({{ $fields->count() }})</summary><table><thead><tr><th>Field</th><th>Handle</th><th>Type</th></tr></thead><tbody>
    @foreach ($fields as $field)<tr><td>{{ $field->display() }}</td><td><code>{{ $field->handle() }}</code></td><td>{{ $field->type() }}</td></tr>@endforeach
  </tbody></table></details>
</section>
@endforeach
@empty <p>Create a collection to inspect its blueprint fields.</p>
@endforelse
</div>
@endsection
@section('scripts')
<script defer src="{{ cp_route('nova.preview-script') }}?v=2"></script>
@endsection
