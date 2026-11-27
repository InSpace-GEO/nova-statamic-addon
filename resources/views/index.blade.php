@extends('statamic::layout')
@section('title', 'NOVA field mapping')
@section('content')
<link rel="stylesheet" href="{{ cp_route('nova.editor-style') }}">
<div class="nova-publishing-app" data-nova-wizard>
  <header class="nova-brand-header"><span class="nova-wordmark" role="img" aria-label="InSpace"></span><div class="nova-brand-product"><span class="nova-brand-title">NOVA Publishing</span><span class="nova-brand-caption">Statamic</span></div></header>
  <nav class="nova-panel-nav" aria-label="NOVA settings"><button type="button" data-panel="layout" aria-pressed="true">Layout setup</button><button type="button" data-panel="connection" aria-pressed="false">NOVA connection</button></nav>
  <section data-nova-connection hidden class="nova-connection">
    <h2>Connection details</h2>
    <form action="{{ cp_route("nova.connection") }}" method="post">@csrf
      <fieldset disabled>
        <label>NOVA service URL<input type="url" name="base_url" required></label>
        <label>Website identifier (UUID)<input name="site_id" required></label>
        <label>Website access token<input type="password" name="token" autocomplete="new-password"></label>
        <label>Ready webhook notification URL<input readonly value="{{ route('nova.ready') }}"></label>
        <label>Notification signing secret<input type="password" name="webhook_secret" autocomplete="new-password"></label>
        <label>Posting user<input type="email" name="posting_user_email" placeholder="editor@example.com"></label>
        <label>Webhook publication mode<select name="publication_mode"><option value="draft">Accept draft deliveries only</option><option value="delivery">Allow deliveries to publish new entries</option><option value="delivery_updates">Allow deliveries to publish and update NOVA entries</option></select></label>
        <button type="submit" class="nova-button nova-button-primary">Save connection</button>
      </fieldset>
    </form>
    <p role="status" aria-live="polite"></p>
    <h2>Delivery history</h2>
    <p>Released deliveries reported by posting-service for this website.</p>
    <button type="button" data-refresh disabled>Refresh deliveries</button>
    <p data-empty>No deliveries recorded.</p>
    <table><thead><tr><th>Created</th><th>Delivery ID</th><th>Content version</th></tr></thead><tbody></tbody></table>
    <h2>Delivery log</h2>
    <p data-discovery-completed hidden></p>
    <p data-discovery-retry hidden></p>
    <section data-failed-deliveries hidden>
      <h3>Waiting to retry</h3>
      <table><thead><tr><th>Delivery ID</th><th>Last error</th><th>Next retry</th><th>Action</th></tr></thead><tbody></tbody></table>
    </section>
    <p data-log-empty>No local delivery inspections recorded.</p>
    <button type="button" data-check-deliveries disabled>Check for pending deliveries</button>
    <button type="button" data-refresh-log>Refresh delivery log</button>
    <table><thead><tr><th>Time</th><th>Delivery ID</th><th>Result</th></tr></thead><tbody data-delivery-log></tbody></table>
  </section>
  <div data-layout-panel>
  <h2 class="nova-layout-title">Layout setup</h2>
  <nav class="nova-steps" aria-label="Layout setup steps" hidden>
    <button type="button" data-step="1">1. Destination &amp; approach</button>
    <button type="button" data-step="2">2. Choose a design</button>
    <button type="button" data-step="3">3. Content rules</button>
  </nav>
  <section data-destination hidden class="nova-destination">
    <h3>Destination &amp; approach</h3><p>Choose where the content belongs. A static template uses the fields of an existing page or entry.</p>
    @if ($sites->count() > 1)
      <label class="nova-type">Statamic site<select data-mapping-site>
        @foreach ($sites as $site)<option value="{{ cp_route('nova.index', ['novaSite'=>$site->handle()]) }}" @selected($mappingSite === $site->handle())>{{ $site->name() }} ({{ $site->locale() }})</option>@endforeach
        <option value="{{ cp_route('nova.index', ['allSites'=>1]) }}" @selected($mappingSite === null)>All editable sites</option>
      </select></label>
    @endif
    <label class="nova-type">NOVA content type<select data-type><option value="service">Service</option><option value="informative">Informative</option><option value="category">Category</option></select></label>
    <div class="nova-choices"></div>
  </section>
@forelse ($collections->sortByDesc(fn ($collection) => $collection->revisionsEnabled()) as $collection)
@foreach ($collection->entryBlueprints() as $blueprint)
@php
    $examples = $collection->queryEntries()->where('blueprint',$blueprint->handle());
    $examples->whereIn('site',$mappingSite === null ? $sites->keys()->all() : [$mappingSite]);
    $fields = $blueprint->fields()->all();
    $editable = $fields->filter(fn ($f) => \InSpace\NovaStatamic\NativeField::layoutType($f));
@endphp
<section class="nova-editor">
  <header class="nova-head"><h2>{{ $collection->title() }} · {{ $blueprint->title() }}</h2></header>
  @if ($editable->isNotEmpty() || $fields->contains(fn ($field) => in_array($field->type(),['markdown','replicator','grid','group','bard'],true)))
    <form method="post" data-nova-preview class="nova-workspace" data-rule-url="{{ cp_route('nova.rules') }}">
      @csrf
      <div class="nova-controls">
        <label class="nova-example-picker">Example entry<select name="entry" required>
        @php
            $options = $examples->limit(100)->get()->filter(fn ($entry) => auth()->user()->can('edit',$entry))
                ->map(fn ($entry) => \InSpace\NovaStatamic\ExamplePreview::option($entry))->values()->all();
        @endphp
        @foreach (\InSpace\NovaStatamic\ExamplePreview::labels($options,\Statamic\Facades\Site::hasMultiple()) as $option)
          <option value="{{ $option['id'] }}" data-url="{{ $option['url'] }}">{{ $option['label'] }}</option>
        @endforeach
        </select></label>
        <div class="nova-example-search" data-example-search data-site="{{ $mappingSite }}" data-url="{{ cp_route('nova.examples') }}" data-collection="{{ $collection->handle() }}" data-blueprint="{{ $blueprint->handle() }}">
          <label>Find an example by title or page path<input type="search" maxlength="200"></label>
          <button type="button" class="nova-button">Search entries</button>
          <select aria-label="Matching entries" hidden></select>
          <p role="status" aria-live="polite"></p>
        </div>
        <label>Destination field<select name="field" required>
        @foreach ($editable as $field)<option value="{{ $field->handle() }}" data-value-type="{{ \InSpace\NovaStatamic\NativeField::layoutType($field) }}">{{ $field->display() }}</option>@endforeach
        </select></label>
        <div class="nova-rules">
          <fieldset data-rule-inputs disabled>
            <details data-field-overview>
              <summary>Field overview</summary>
              <label>Search fields<input type="search" data-field-search autocomplete="off"></label>
              <label>Show fields<select data-field-filter><option value="">All fields</option><option value="mapped">Mapped</option><option value="omit">Omitted</option><option value="unmapped">Keep existing content</option><option value="missing">Missing fields</option></select></label>
              <div data-field-results></div>
              <p data-field-empty role="status" hidden>No fields match this search.</p>
            </details>
            <details data-missing-fields open hidden><summary>Missing destination fields</summary>
              <p>Choose a replacement or remove the rule, then save the layout before syncing.</p>
              <div data-repair-list></div>
            </details>
            <label>What type of content should go in this field?<select name="purpose"></select></label>
            <label hidden>Terms for new entries<select multiple data-fixed-terms></select><span class="nova-help" data-term-help aria-live="polite"></span></label>
            <label hidden>Name this custom purpose<input type="text" name="customPurpose" maxlength="160"></label>
            <label data-require-label hidden><input type="checkbox" data-require-value> Require a supplied value for this field</label>
            <details data-guidance><summary>Extra Field Context</summary><label>Field guidance<textarea name="instructions" maxlength="1000"></textarea></label></details>
            <details><summary>SEO metadata</summary><p>Choose which metadata fields NOVA should fill. Deselect a field to keep its existing value.</p><div data-seo-fields></div></details>
            <details><summary>Extra Template Context (optional)</summary><label>Instructions for the whole template<textarea name="templateInstructions" maxlength="8000"></textarea></label></details>
          </fieldset>
          <div class="nova-rule-actions"><button type="button" class="nova-button nova-button-primary" data-save-layout disabled>Save layout</button><button type="button" class="nova-button-text" data-sync-layout>Sync as content type default</button><button type="button" class="nova-button-text" data-sync-collection hidden></button><button type="button" class="nova-button-text" data-reload-rule hidden>Reload layout</button></div>
          <p class="nova-help" data-rule-status role="status"></p>
        </div>
      </div>
      <div class="nova-preview">
  <div class="nova-toolbar"><h3>Page preview</h3>
    <div class="nova-preview-sizes" role="group" aria-label="Preview viewport">
      <button type="button" data-preview-size="desktop" aria-pressed="true">Desktop · 1440 px</button>
      <button type="button" data-preview-size="mobile" aria-pressed="false">Mobile · 390 px</button>
    </div>
  </div>
  <div class="nova-viewport"><iframe title="Selected page preview" sandbox="allow-same-origin"></iframe></div>
  <p class="nova-status" role="status"></p>
  <div class="nova-preview-key" aria-label="Preview outlines">
    <span class="nova-key-available">Available</span><span class="nova-key-mapped">Mapped</span>
    <span class="nova-key-omit">Omitted</span><span class="nova-key-selected">Selected</span>
    <span class="nova-key-mixed" data-preview-mixed hidden>Mapped and omitted fields</span>
  </div>
</div>
    </form>
  @else
    <p class="nova-controls">This blueprint has no supported text fields.</p>
  @endif
  <details><summary>Field inventory ({{ $fields->count() }})</summary><table><thead><tr><th>Field</th><th>Handle</th><th>Type</th></tr></thead><tbody>
    @foreach ($fields as $field)<tr><td>{{ $field->display() }}</td><td><code>{{ $field->handle() }}</code></td><td>{{ $field->type() }}</td></tr>@endforeach
  </tbody></table></details>
</section>
@endforeach
@empty <p>No collections are available for this site selection.</p>
@endforelse
  </div>
</div>
@endsection
@section('scripts')
<script defer src="{{ cp_route('nova.preview-script') }}?v=8"></script>
@endsection
