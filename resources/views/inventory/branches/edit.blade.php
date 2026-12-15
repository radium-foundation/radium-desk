@extends('layouts.app')

@section('title', 'Edit '.$branch->displayName())

@section('content')
    <div class="mb-4">
        <h1 class="h3 mb-1">Edit {{ $branch->displayName() }}</h1>
    </div>
    @include('inventory.partials.workspace-nav', ['active' => 'branches'])
    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <form method="POST" action="{{ route('inventory.branches.update', $branch) }}">
                @csrf
                @method('PUT')
                @include('inventory.branches.partials.form')
                <div class="mt-4 d-flex gap-2">
                    <button class="btn btn-primary">Save</button>
                    <a href="{{ route('inventory.branches.index') }}" class="btn btn-outline-secondary">Back</a>
                </div>
            </form>
        </div>
    </div>
@endsection
