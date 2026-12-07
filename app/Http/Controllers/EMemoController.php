<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * eMemo placeholders. The navigation links to these pages so nothing 404s
 * while the eMemo module is being built.
 */
class EMemoController extends Controller
{
    private const PAGES = [
        'create' => ['title' => 'Create Memo', 'description' => 'You will be able to draft and send internal memos here.'],
        'dashboard' => ['title' => 'Memo Dashboard', 'description' => 'An overview of your memos and their progress will appear here.'],
        'inbox' => ['title' => 'Memo Inbox', 'description' => 'Memos sent to you or your department will appear here.'],
    ];

    public function create(): Response
    {
        return $this->comingSoon('create');
    }

    /** Linked from the home page's quick actions (not the header menu). */
    public function inbox(): Response
    {
        return $this->comingSoon('inbox');
    }

    /** The home page's "Search memos" lands here until memo search exists. */
    public function dashboard(Request $request): Response
    {
        $query = mb_substr(trim((string) $request->query('q', '')), 0, 200);

        return $this->comingSoon('dashboard', ['query' => $query === '' ? null : $query]);
    }

    /** @param array<string, mixed> $extra */
    private function comingSoon(string $page, array $extra = []): Response
    {
        return Inertia::render('ememo/coming-soon', [
            'page' => $page,
            ...self::PAGES[$page],
            ...$extra,
        ]);
    }
}
