<?php

namespace App\Http\Controllers;

use App\Services\ShortLinks\ShortLinkService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

class ShortLinkRedirectController extends Controller
{
    public function __construct(
        private readonly ShortLinkService $shortLinks,
    ) {}

    public function root(): RedirectResponse
    {
        $target = (string) config('short_links.root_redirect_url', 'https://radiumbox.com');

        return redirect()->away($target, 302)
            ->header('Cache-Control', 'no-store, private');
    }

    public function show(string $slug): RedirectResponse|Response
    {
        $link = $this->shortLinks->findBySlug($slug);
        if ($link === null || ! $link->isResolvable()) {
            abort(404);
        }

        $link->recordClick();

        return redirect()->away($link->target_url, 302)
            ->header('Cache-Control', 'no-store, private');
    }
}
