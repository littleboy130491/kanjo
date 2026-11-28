<?php

namespace App\Http\Controllers;

use App\Http\Middleware\DocumentAccessMiddleware;
use App\Http\Middleware\DocumentAuthThrottleMiddleware;
use App\Models\CustomDoc;
use App\Services\DocumentViewLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class CustomDocViewController extends Controller
{
    public function show(Request $request, string $slug)
    {
        /** @var CustomDoc|null $customDoc */
        $customDoc = $request->attributes->get('document');

        if (! $customDoc) {
            abort(404);
        }

        $locale = $this->resolveLocale($request, $customDoc);
        app()->setLocale($locale);

        $customDoc->loadMissing(['company']);

        DocumentViewLogger::record($customDoc, 'html');

        return view('custom-docs.show', [
            'customDoc' => $customDoc,
            'locale' => $locale,
            'slug' => $slug,
        ]);
    }

    public function authenticateRedirect(Request $request, string $slug): RedirectResponse
    {
        return redirect()->route('docs.show', $this->buildRouteParameters(
            $slug,
            $this->resolveDocument($slug),
            $request->query('lang'),
        ));
    }

    public function authenticate(Request $request, string $slug): RedirectResponse
    {
        $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $documentNumber = str_replace('-', '/', $slug);

        $customDoc = CustomDoc::query()
            ->where(fn ($query) => $query
                ->where('slug', $slug)
                ->orWhere('document_number', $documentNumber))
            ->first();

        if (! $customDoc || $customDoc->status->value !== 'published') {
            abort(404);
        }

        $isDocumentCredential = filled($customDoc->access_username) && filled($customDoc->access_password);
        $expectedUsername = $isDocumentCredential
            ? $customDoc->access_username
            : config('app.global_access_username');

        $expectedPassword = $isDocumentCredential
            ? $customDoc->access_password
            : config('app.global_access_password');

        if (! $expectedUsername || ! $expectedPassword) {
            abort(403, 'Document access credentials are not configured.');
        }

        $usernameMatches = hash_equals($expectedUsername, (string) $request->string('username'));
        $passwordMatches = DocumentAccessMiddleware::passwordsMatch(
            (string) $request->string('password'),
            $expectedPassword,
        );

        if (! $usernameMatches || ! $passwordMatches) {
            RateLimiter::hit(
                DocumentAuthThrottleMiddleware::key($request),
                DocumentAuthThrottleMiddleware::DECAY_SECONDS,
            );

            return back()->withErrors([
                'credentials' => 'Invalid credentials.',
            ])->withInput();
        }

        RateLimiter::clear(DocumentAuthThrottleMiddleware::key($request));

        $request->session()->put([
            DocumentAccessMiddleware::sessionKey('docs', $customDoc->id) => true,
            DocumentAccessMiddleware::versionKey('docs', $customDoc->id) => DocumentAccessMiddleware::credentialVersion($customDoc),
        ]);

        return redirect()->route('docs.show', $this->buildRouteParameters(
            $slug,
            $customDoc,
            $request->input('lang'),
        ));
    }

    private function resolveLocale(Request $request, ?CustomDoc $customDoc = null): string
    {
        if (! ($customDoc?->activate_translation)) {
            return config('app.locale', 'en');
        }

        $supported = config('app.supported_locales', ['en', 'id']);
        $locale = (string) $request->query('lang', config('app.locale', 'en'));

        return in_array($locale, $supported, true) ? $locale : config('app.locale', 'en');
    }

    private function resolveDocument(string $slug): ?CustomDoc
    {
        $documentNumber = str_replace('-', '/', $slug);

        return CustomDoc::query()
            ->where(fn ($query) => $query
                ->where('slug', $slug)
                ->orWhere('document_number', $documentNumber))
            ->first();
    }

    /**
     * @return array<string, string>
     */
    private function buildRouteParameters(string $slug, ?CustomDoc $customDoc, mixed $lang): array
    {
        $parameters = ['slug' => $slug];

        if ($customDoc?->activate_translation && is_string($lang) && $lang !== '') {
            $parameters['lang'] = $lang;
        }

        return $parameters;
    }
}
