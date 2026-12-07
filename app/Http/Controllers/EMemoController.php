<?php

namespace App\Http\Controllers;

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
    ];

    public function create(): Response
    {
        return $this->comingSoon('create');
    }

    public function dashboard(): Response
    {
        return $this->comingSoon('dashboard');
    }

    private function comingSoon(string $page): Response
    {
        return Inertia::render('ememo/coming-soon', [
            'page' => $page,
            ...self::PAGES[$page],
        ]);
    }
}
