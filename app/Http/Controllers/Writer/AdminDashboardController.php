<?php

namespace App\Http\Controllers\Writer;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Post;
use App\Models\Writer;
use Inertia\Inertia;
use Inertia\Response;

class AdminDashboardController extends Controller
{
    public function __invoke(): Response
    {
        $roles = Writer::query()
            ->selectRaw('role, COUNT(*) as total')
            ->groupBy('role')
            ->pluck('total', 'role');

        $posts = Post::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return Inertia::render('Writer/Admin/Dashboard', [
            'stats' => [
                'users' => (int) $roles->sum(),
                'admins' => (int) ($roles['admin'] ?? 0),
                'users_only' => (int) ($roles['writer'] ?? 0),
                'posts' => (int) $posts->sum(),
                'drafts' => (int) ($posts['draft'] ?? 0),
                'published' => (int) ($posts['published'] ?? 0),
                'scheduled' => (int) ($posts['scheduled'] ?? 0),
                'contacts' => Contact::query()->count(),
            ],
            'recentPosts' => Post::query()
                ->with('writer:id,name')
                ->latest()
                ->limit(5)
                ->get()
                ->map(fn (Post $post) => [
                    'id' => $post->id,
                    'title' => $post->title,
                    'status' => $post->status,
                    'author' => $post->writer?->name,
                ]),
            'recentContacts' => Contact::query()
                ->latest()
                ->limit(5)
                ->get(['id', 'name', 'email']),
        ]);
    }
}
