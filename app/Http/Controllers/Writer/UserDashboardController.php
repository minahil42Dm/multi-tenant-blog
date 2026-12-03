<?php

namespace App\Http\Controllers\Writer;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Post;
use App\Models\Writer;
use Inertia\Inertia;
use Inertia\Response;

class UserDashboardController extends Controller
{
    public function __invoke(): Response
    {
        $writer = auth('writer')->user();
        abort_unless($writer instanceof Writer, 403);

        $posts = Post::query()
            ->where('user_id', $writer->getKey())
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return Inertia::render('Writer/App/Dashboard', [
            'stats' => [
                'posts' => (int) $posts->sum(),
                'drafts' => (int) ($posts['draft'] ?? 0),
                'published' => (int) ($posts['published'] ?? 0),
                'scheduled' => (int) ($posts['scheduled'] ?? 0),
                'contacts' => Contact::query()->visibleTo($writer)->count(),
                'shared_contacts' => Contact::query()->visibleTo($writer)->where('owner_id', '!=', $writer->getKey())->count(),
            ],
            'recentPosts' => Post::query()
                ->where('user_id', $writer->getKey())
                ->latest()
                ->limit(5)
                ->get(['id', 'title', 'status']),
            'profile' => [
                'name' => $writer->name,
                'email' => $writer->email,
                'role' => $writer->role?->value,
            ],
        ]);
    }
}
