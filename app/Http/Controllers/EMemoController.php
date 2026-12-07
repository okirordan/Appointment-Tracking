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
        'inbox' => ['title' => 'Memo Inbox', 'description' => 'Memos sent to you and your office will appear here.'],
        'create' => ['title' => 'Create Memo', 'description' => 'You will be able to draft and send internal memos here.'],
        'loose-minute' => ['title' => 'Loose Minute', 'description' => 'You will be able to write and route loose minutes here.'],
    ];

    public function inbox(): Response
    {
        return $this->comingSoon('inbox');
    }

    public function create(): Response
    {
        return $this->comingSoon('create');
    }

    public function looseMinute(): Response
    {
        return $this->comingSoon('loose-minute');
    }

    private function comingSoon(string $page): Response
    {
        return Inertia::render('ememo/coming-soon', [
            'page' => $page,
            ...self::PAGES[$page],
        ]);
    }
}
