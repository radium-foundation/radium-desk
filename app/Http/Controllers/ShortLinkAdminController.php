<?php

namespace App\Http\Controllers;

use App\Models\ShortLink;
use App\Services\ShortLinks\ShortLinkService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

class ShortLinkAdminController extends Controller
{
    public function __construct(
        private readonly ShortLinkService $shortLinks,
    ) {}

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $search = trim((string) $request->query('q', ''));

        $links = ShortLink::query()
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($inner) use ($search): void {
                    $inner->where('slug', 'like', '%'.$search.'%')
                        ->orWhere('target_url', 'like', '%'.$search.'%')
                        ->orWhere('title', 'like', '%'.$search.'%')
                        ->orWhere('source', 'like', '%'.$search.'%');
                });
            })
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        return view('short-links.index', [
            'links' => $links,
            'search' => $search,
            'editing' => null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->persist($request);

        return redirect()
            ->route('short-links.index')
            ->with('status', 'short-link-saved');
    }

    public function edit(Request $request, ShortLink $shortLink): View
    {
        $this->authorizeAdmin($request);

        $links = ShortLink::query()->orderByDesc('id')->paginate(50);

        return view('short-links.index', [
            'links' => $links,
            'search' => '',
            'editing' => $shortLink,
        ]);
    }

    public function update(Request $request, ShortLink $shortLink): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->persist($request, $shortLink);

        return redirect()
            ->route('short-links.index')
            ->with('status', 'short-link-saved');
    }

    public function toggle(Request $request, ShortLink $shortLink): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $shortLink->is_active = ! $shortLink->is_active;
        $shortLink->save();

        return redirect()
            ->route('short-links.index')
            ->with('status', 'short-link-saved');
    }

    private function persist(Request $request, ?ShortLink $existing = null): ShortLink
    {
        $validated = $request->validate([
            'slug' => ['nullable', 'string', 'max:120'],
            'target_url' => ['required', 'string', 'max:4000'],
            'title' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $targetUrl = $this->shortLinks->assertSafeHttpUrl($validated['target_url']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'target_url' => $exception->getMessage(),
            ]);
        }

        $slug = $this->shortLinks->normalizeSlug((string) ($validated['slug'] ?? ''));
        if ($slug !== '') {
            $this->shortLinks->assertValidSlug($slug);
        }

        if ($existing !== null && $slug === '') {
            $slug = $existing->slug;
        }

        if ($slug !== '') {
            $collision = ShortLink::query()
                ->where('slug', $slug)
                ->when($existing !== null, fn ($query) => $query->where('id', '!=', $existing->id))
                ->exists();
            if ($collision) {
                throw ValidationException::withMessages([
                    'slug' => 'That short slug is already in use.',
                ]);
            }
        }

        if ($existing !== null) {
            $existing->fill([
                'slug' => $slug,
                'target_url' => $targetUrl,
                'target_url_hash' => $this->shortLinks->hashTargetUrl($targetUrl),
                'title' => $validated['title'] ?? null,
                'is_active' => $request->boolean('is_active', $existing->is_active),
            ])->save();

            return $existing->refresh();
        }

        return $this->shortLinks->upsert([
            'slug' => $slug !== '' ? $slug : null,
            'target_url' => $targetUrl,
            'title' => $validated['title'] ?? null,
            'source' => 'manual',
            'is_static' => $slug !== '',
            'is_active' => $request->boolean('is_active', true),
            'created_by' => $request->user()?->id,
        ]);
    }

    private function authorizeAdmin(Request $request): void
    {
        $user = $request->user();
        if ($user === null || ! $user->hasAnyRole(RolePermissionSeeder::ADMIN_TEAM_ROLES)) {
            abort(403);
        }
    }
}
