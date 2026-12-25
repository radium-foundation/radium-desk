@extends('layouts.app')

@section('title', 'Short Links')

@section('content')
    <div class="mb-4 d-flex flex-wrap justify-content-between align-items-start gap-3">
        <div>
            <h1 class="h3 mb-1">Short Links</h1>
            <p class="text-muted mb-0">
                Self-hosted {{ config('short_links.scheme') }}://{{ config('short_links.domain') }} redirects.
                Public shortening stays off until DNS cutover.
            </p>
        </div>
        <form method="GET" action="{{ route('short-links.index') }}" class="d-flex gap-2">
            <input type="search" name="q" value="{{ $search }}" class="form-control" placeholder="Search slug, title, or URL" aria-label="Search short links">
            <button type="submit" class="btn btn-outline-secondary">Search</button>
        </form>
    </div>

    @include('navigation.control-and-admin-workspace-nav', ['active' => 'short_links'])

    @if(session('status') === 'short-link-saved')
        <div class="alert alert-success">Short link saved.</div>
    @endif

    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3">
                    <h2 class="h6 mb-0">{{ $editing ? 'Edit short link' : 'Create short link' }}</h2>
                </div>
                <div class="card-body">
                    <form method="POST" action="{{ $editing ? route('short-links.update', $editing) : route('short-links.store') }}">
                        @csrf
                        @if($editing)
                            @method('PUT')
                        @endif

                        <div class="mb-3">
                            <label for="slug" class="form-label">Custom slug</label>
                            <input type="text" id="slug" name="slug"
                                   class="form-control @error('slug') is-invalid @enderror"
                                   value="{{ old('slug', $editing?->slug) }}"
                                   placeholder="Leave blank to auto-generate">
                            @error('slug')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-3">
                            <label for="target_url" class="form-label">Target URL</label>
                            <input type="url" id="target_url" name="target_url"
                                   class="form-control @error('target_url') is-invalid @enderror"
                                   value="{{ old('target_url', $editing?->target_url) }}" required>
                            @error('target_url')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-3">
                            <label for="title" class="form-label">Title</label>
                            <input type="text" id="title" name="title"
                                   class="form-control @error('title') is-invalid @enderror"
                                   value="{{ old('title', $editing?->title) }}">
                            @error('title')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="form-check mb-3">
                            <input type="hidden" name="is_active" value="0">
                            <input class="form-check-input" type="checkbox" value="1" id="is_active" name="is_active"
                                   @checked(old('is_active', $editing?->is_active ?? true))>
                            <label class="form-check-label" for="is_active">Active</label>
                        </div>

                        <button type="submit" class="btn btn-primary w-100">{{ $editing ? 'Save changes' : 'Create link' }}</button>
                        @if($editing)
                            <a href="{{ route('short-links.index') }}" class="btn btn-link w-100 mt-2">Cancel edit</a>
                        @endif
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card border-0 shadow-sm">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Short URL</th>
                                <th>Target</th>
                                <th>Title</th>
                                <th>Source</th>
                                <th>Clicks</th>
                                <th>Active</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($links as $link)
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <code>{{ $link->publicUrl() }}</code>
                                            <button type="button" class="btn btn-sm btn-outline-secondary"
                                                    data-copy-short-link="{{ $link->publicUrl() }}">Copy</button>
                                        </div>
                                    </td>
                                    <td class="text-break" style="max-width: 18rem;">{{ $link->target_url }}</td>
                                    <td>{{ $link->title ?: '—' }}</td>
                                    <td><span class="badge text-bg-light border">{{ $link->sourceBadge() }}</span></td>
                                    <td>{{ $link->click_count }}</td>
                                    <td>
                                        <form method="POST" action="{{ route('short-links.toggle', $link) }}">
                                            @csrf
                                            @method('PATCH')
                                            <button type="submit" class="btn btn-sm {{ $link->is_active ? 'btn-success' : 'btn-outline-secondary' }}">
                                                {{ $link->is_active ? 'On' : 'Off' }}
                                            </button>
                                        </form>
                                    </td>
                                    <td>
                                        <a href="{{ route('short-links.edit', $link) }}" class="btn btn-sm btn-outline-primary">Edit</a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="text-muted">No short links yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if($links->hasPages())
                    <div class="card-footer bg-white">{{ $links->links() }}</div>
                @endif
            </div>
        </div>
    </div>

    <script>
        document.querySelectorAll('[data-copy-short-link]').forEach((button) => {
            button.addEventListener('click', async () => {
                const value = button.getAttribute('data-copy-short-link') || '';
                try {
                    await navigator.clipboard.writeText(value);
                    button.textContent = 'Copied';
                    setTimeout(() => { button.textContent = 'Copy'; }, 1200);
                } catch (error) {
                    button.textContent = 'Copy failed';
                }
            });
        });
    </script>
@endsection
