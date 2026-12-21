<?php

namespace App\Http\Middleware;

use App\Exceptions\BranchSelectionRequired;
use App\Support\BranchContext;
use Closure;
use Illuminate\Http\Request;

/**
 * Resolves the signed-in user's branch context for this request and guards it:
 * a form or AJAX call rendered for one branch is refused once the context has
 * changed (another tab switched branch), and in All branches mode Admin cannot
 * open pages that add branch-owned records.
 */
class ApplyBranchContext
{
    /** Routes that may change the context or never write branch data. */
    private const STALE_EXEMPT = ['branch-context.switch', 'logout'];

    /** Create pages for institute-wide data, open in All branches mode. */
    private const INSTITUTE_WIDE_CREATE = ['branches.create', 'courses.create', 'accounts.create', 'contacts.create'];

    public function __construct(private BranchContext $context) {}

    public function handle(Request $request, Closure $next)
    {
        $session = $request->hasSession() ? $request->session() : null;
        $warning = $this->context->resolve($request->user(), $session);
        if ($warning && $session) {
            $session->flash('warning', $warning); // survives a redirect (e.g. /dashboard)
        }

        try {
            return $this->guard($request) ?? $next($request);
        } finally {
            // The response is built by now; later code in this process (tests, queued sync work) must not inherit it.
            $this->context->reset();
        }
    }

    private function guard(Request $request)
    {
        $route = $request->route()?->getName();
        $current = $this->context->token();
        if ($current !== null && ! $request->isMethodSafe() && ! in_array($route, self::STALE_EXEMPT, true)) {
            $sent = $request->header(BranchContext::HEADER) ?? $request->input(BranchContext::FIELD);
            if (is_string($sent) && $sent !== '' && $sent !== $current) {
                return $this->refuse($request, 'This page was opened for '.BranchContext::labelForToken($sent)
                    .', but you are now working in '.$this->context->label().'. Nothing was saved. Reload the page and try again.');
            }
        }

        if ($this->context->isAll() && $request->isMethod('GET') && $route
            && (str_ends_with($route, '.create') || $route === 'leads.convert')
            && ! in_array($route, self::INSTITUTE_WIDE_CREATE, true)) {
            return $this->refuse($request, BranchSelectionRequired::MESSAGE);
        }

        return null;
    }

    private function refuse(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 409);
        }
        $back = url()->previous();
        $target = $back && $back !== $request->fullUrl() ? $back : route('dashboard');

        return redirect()->to($target)->withInput($request->except(['_token', 'password', 'password_confirmation', BranchContext::FIELD]))
            ->with('error', $message);
    }
}
