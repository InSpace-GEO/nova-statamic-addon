@extends('statamic::layout')
@section('title', 'NOVA field mapping')
@section('content')
<h1>NOVA field mapping</h1>
@forelse ($collections as $collection)
    <h2>{{ $collection->title() }}</h2>
    @foreach ($collection->entryBlueprints() as $blueprint)
        <h3>{{ $blueprint->title() }}</h3>
        <table>
            <thead><tr><th>Field</th><th>Handle</th><th>Field type</th></tr></thead>
            <tbody>
            @foreach ($blueprint->fields()->all() as $field)
                <tr><td>{{ $field->display() }}</td><td>{{ $field->handle() }}</td><td>{{ $field->type() }}</td></tr>
            @endforeach
            </tbody>
        </table>
        @if ($collection->revisionsEnabled())
            <form method="post" action="{{ cp_route('nova.draft') }}" data-nova-preview>
                @csrf
                <label>Example entry <select name="entry" required>
                    @foreach ($collection->queryEntries()->where('blueprint', $blueprint->handle())->limit(100)->get() as $entry)
                        <option value="{{ $entry->id() }}" data-url="{{ $entry->url() }}">{{ $entry->get('title') }}</option>
                    @endforeach
                </select></label>
                <label>Destination field <select name="field" required>
                    @foreach ($blueprint->fields()->all() as $field)
                        @if (in_array($field->type(), ['text', 'textarea'], true))
                            <option value="{{ $field->handle() }}">{{ $field->display() }}</option>
                        @endif
                    @endforeach
                </select></label>
                <label>Proposed copy <textarea name="value" required></textarea></label>
                <p role="status"></p>
                <iframe title="Example page with selected field" sandbox="allow-same-origin" style="width:100%;height:220px"></iframe>
                <button type="submit">Create preview draft</button>
            </form>
        @endif
    @endforeach
@empty
    <p>Create a collection to inspect its blueprint fields.</p>
@endforelse
@endsection
@section('scripts')
<script defer src="{{ cp_route('nova.preview-script') }}"></script>
@endsection
