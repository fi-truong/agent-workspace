<?php

namespace App\Http\Controllers;

use App\Models\ShowcaseComment;
use App\Models\ShowcasePost;
use App\Models\ShowcaseUse;
use App\Models\ShowcaseView;
use App\Models\User;
use App\Services\KnowledgeService;
use App\Services\PiiFilterService;
use App\Support\AgentCategories;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SharingShowcaseController extends Controller
{
    private const GALLERY_FILE = 'showcase/agent-showcase-2026-12-16.html';

    private const GALLERY_FILE_HASH = '8b4ce69c96a57a6511f3355457000fa4b5476bc37db6d453106a214929ec3b7b';

    private const GALLERY_AGENT_COUNT = 12;

    private const GALLERY_VOTE_LIMIT = 3;

    private const GALLERY_VOTING_CLOSES_AT = '2026-12-17 00:00:00';

    public function index(Request $request)
    {
        $query = ShowcasePost::with(['author', 'tags', 'sourceAgent:id,category_group,category'])
            ->withCount('comments')
            ->where('status', 'published')->visibleTo($request->user());

        $group = $request->string('group')->toString();
        $category = $request->string('category')->toString();
        $group = isset(AgentCategories::GROUPS[$group]) ? $group : '';
        $category = AgentCategories::contains($group, $category) ? $category : '';
        if ($group !== '') {
            $query->whereHas('sourceAgent', function ($agent) use ($group, $category): void {
                $agent->where('category_group', $group);
                if ($category !== '') {
                    $agent->where('category', $category);
                }
            });
        }

        // Search (title, description, author name, department)
        $search = $request->string('search')->trim()->toString();
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%")
                    ->orWhereHas('author', fn ($a) => $a->where('name', 'like', "%{$search}%"));
            });
        }

        // Department filter
        if ($request->filled('department')) {
            $query->where('department', $request->department);
        }

        // View tabs use live activity data, never the legacy badge cache.
        $view = $request->get('view', 'all');
        switch ($view) {
            case 'trending':
                $query->orderByDesc('views_count')->orderByDesc('uses_count');
                break;
            case 'new':
                $query->where('published_at', '>=', now()->subDays(7))->orderByDesc('published_at');
                break;
            case 'mostused':
                $query->orderByDesc('uses_count')->orderByDesc('views_count');
                break;
            case 'all':
            default:
                $query->latest();
                break;
        }

        // Pagination - 9 per page (3-col grid)
        $paginator = $query->paginate(9)->withQueryString();

        $showcases = $paginator->getCollection()->map(function ($post) {
            return [
                'id' => $post->id,
                'author' => $post->author?->name ?? 'Unknown',
                'authorInitials' => $post->author?->initials ?? '?',
                'department' => $post->department,
                'title' => $post->title,
                'description' => $post->description,
                'classification' => $post->sourceAgent?->classification_label,
                'tags' => $post->tags->pluck('name')->toArray(),
                'views' => $post->views_count,
                'comments' => $post->comments_count,
                'uses' => $post->uses_count,
                'badge' => $this->badgeFor($post),
                'url' => route('ai-plus.sharing-showcase.show', $post->id),
            ];
        });

        // Departments for filter chips
        $departments = ShowcasePost::select('department')->distinct()
            ->where('status', 'published')->visibleTo($request->user())->whereNotNull('department')
            ->orderBy('department')->pluck('department')->toArray();

        return view('ai-plus.sharing-showcase.index', [
            'showcases' => collect($showcases),
            'paginator' => $paginator,
            'departments' => $departments,
            'groups' => AgentCategories::GROUPS,
            'categories' => AgentCategories::CATEGORIES,
            'selectedGroup' => $group,
            'selectedCategory' => $category,
            'view' => $view,
            'viewingAs' => 'Teacher / Staff',
            'galleryAvailable' => Storage::disk('local')->fileExists(self::GALLERY_FILE),
            'totalAgents' => ShowcasePost::where('status', 'published')->visibleTo($request->user())->count(),
            'totalDepartments' => count($departments),
            'totalComments' => ShowcaseComment::whereIn('showcase_post_id', ShowcasePost::query()->where('status', 'published')->visibleTo($request->user())->select('id'))->count(),
        ]);
    }

    public function gallery(Request $request): BinaryFileResponse|Response
    {
        $disk = Storage::disk('local');
        $document = $disk->get(self::GALLERY_FILE);
        abort_unless(is_string($document), 404);

        // Only the reviewed event file may run with access to the signed-in session.
        if (hash('sha256', $document) === self::GALLERY_FILE_HASH) {
            $document = str_replace(
                "dev:'Ms. Đặng Thị Thùy Giang (AM)'",
                "dev:'Ms. Đặng Thị Thùy Giang (AM), Ms. Đặng Ngọc Hân (AM)'",
                $document,
            );

            return $this->votingGallery($document, $request->user()->name, $this->galleryVotingIsOpen());
        }

        return response()->file($disk->path(self::GALLERY_FILE), [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "sandbox allow-scripts; default-src 'none'; script-src 'unsafe-inline' https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src data:; frame-ancestors 'none'",
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function galleryVotes(Request $request): JsonResponse
    {
        return response()->json(['selected' => $this->gallerySelections($request->user()->id)]);
    }

    public function setGalleryVote(Request $request): JsonResponse
    {
        if (! $this->galleryVotingIsOpen()) {
            return response()->json([
                'code' => 'voting_closed',
                'message' => 'Voting has ended.',
            ], 410);
        }

        $vote = $request->validate([
            'agent_number' => ['required', 'integer', 'min:1', 'max:'.self::GALLERY_AGENT_COUNT],
            'selected' => ['required', 'boolean'],
        ]);
        $userId = $request->user()->id;
        $agent = (int) $vote['agent_number'];
        $selected = $request->boolean('selected');

        return DB::transaction(function () use ($userId, $agent, $selected): JsonResponse {
            // Lock even when this account has no votes yet.
            User::query()->whereKey($userId)->lockForUpdate()->firstOrFail(['id']);
            $choices = $this->gallerySelections($userId);
            $vote = DB::table('showcase_gallery_votes')->where('user_id', $userId)->where('agent_number', $agent);

            if ($selected && ! in_array($agent, $choices, true)) {
                if (count($choices) >= self::GALLERY_VOTE_LIMIT) {
                    return response()->json(['selected' => $choices, 'code' => 'vote_limit'], 409);
                }
                DB::table('showcase_gallery_votes')->insert(['user_id' => $userId, 'agent_number' => $agent]);
            } elseif (! $selected) {
                $vote->delete();
            }

            return response()->json(['selected' => $this->gallerySelections($userId)]);
        }, attempts: 3);
    }

    /** @return list<int> */
    private function gallerySelections(int $userId): array
    {
        $choices = DB::table('showcase_gallery_votes')->where('user_id', $userId)->orderBy('agent_number')
            ->pluck('agent_number')->map(static fn ($agent): int => (int) $agent);

        return array_values($choices->all());
    }

    private function galleryVotingIsOpen(): bool
    {
        return now()->isBefore(Carbon::parse(self::GALLERY_VOTING_CLOSES_AT, config('app.timezone')));
    }

    private function votingGallery(string $document, string $accountName, bool $votingOpen): Response
    {
        $nonce = Str::random(32);
        $document = str_replace(
            [
                '<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>',
                '<script>',
                '</head>',
                '<div class="brand"><i></i>LSTS AI+</div>',
            ],
            [
                '',
                '<script nonce="'.$nonce.'">',
                view('ai-plus.sharing-showcase.gallery-voting', [
                    'nonce' => $nonce,
                    'votingOpen' => $votingOpen,
                ])->render().'</head>',
                view('ai-plus.sharing-showcase.gallery-navigation', ['accountName' => $accountName])->render(),
            ],
            $document,
        );

        return response($document, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "sandbox allow-scripts allow-same-origin; default-src 'none'; script-src 'nonce-{$nonce}'; connect-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function show(Request $request, ShowcasePost $showcase)
    {
        // Only published posts are viewable on the public side
        abort_unless(ShowcasePost::whereKey($showcase->id)->where('status', 'published')->visibleTo($request->user())->exists(), 404);
        $showcase->load('sourceAgent:id,category_group,category');

        // Count one view per signed-in user per Showcase per calendar day.
        $created = ShowcaseView::query()->insertOrIgnore([
            'showcase_post_id' => $showcase->id,
            'user_id' => $request->user()->id,
            'viewed_on' => today()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($created === 1) {
            $showcase->increment('views_count');
        }

        $post = [
            'id' => $showcase->id,
            'author' => $showcase->author?->name ?? 'Unknown',
            'authorInitials' => $showcase->author?->initials ?? '?',
            'department' => $showcase->department,
            'title' => $showcase->title,
            'description' => $showcase->description,
            'classification' => $showcase->sourceAgent?->classification_label,
            'tags' => $showcase->tags->pluck('name')->toArray(),
            'views' => $showcase->views_count,
            'comments' => $showcase->comments()->count(),
            'uses' => $showcase->uses_count,
            'badge' => $this->badgeFor($showcase),
            'created' => $showcase->created_at?->format('d/m/Y'),
        ];

        // Related showcases (same department or shared tags), max 3
        $related = ShowcasePost::where('status', 'published')->visibleTo($request->user())
            ->where('id', '!=', $showcase->id)
            ->where(function ($q) use ($showcase) {
                $q->where('department', $showcase->department)
                    ->orWhereHas('tags', function ($t) use ($showcase) {
                        $t->whereIn('tags.id', $showcase->tags->pluck('id'));
                    });
            })
            ->with('author', 'tags')
            ->withCount('comments')
            ->latest()
            ->limit(3)
            ->get()
            ->map(function ($r) {
                return [
                    'id' => $r->id,
                    'author' => $r->author?->name ?? 'Unknown',
                    'authorInitials' => $r->author?->initials ?? '?',
                    'department' => $r->department,
                    'title' => $r->title,
                    'description' => $r->description,
                    'views' => $r->views_count,
                    'comments' => $r->comments_count,
                    'uses' => $r->uses_count,
                    'badge' => $this->badgeFor($r),
                    'url' => route('ai-plus.sharing-showcase.show', $r->id),
                ];
            });

        $comments = $showcase->comments()
            ->with('user')
            ->oldest()
            ->get();

        return view('ai-plus.sharing-showcase.show', [
            'post' => $post,
            'related' => $related,
            'comments' => $comments,
            'viewingAs' => 'Teacher / Staff',
        ]);
    }

    public function storeComment(Request $request, ShowcasePost $showcase, PiiFilterService $piiFilter): RedirectResponse
    {
        abort_unless(ShowcasePost::whereKey($showcase->id)->where('status', 'published')->visibleTo($request->user())->exists(), 404);

        $data = $request->validate([
            'content' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        if ($piiFilter->scan($data['content'])['flagged']) {
            return back()
                ->withErrors(['content' => 'Comments cannot contain sensitive personal information. Please remove it and try again.'])
                ->withInput()
                ->withFragment('comments');
        }

        $showcase->comments()->create([
            'user_id' => $request->user()->id,
            'content' => $data['content'],
        ]);
        $showcase->update(['comments_count' => $showcase->comments()->count()]);

        return redirect()
            ->route('ai-plus.sharing-showcase.show', $showcase)
            ->with('success', 'Your comment has been posted.')
            ->withFragment('comments');
    }

    public function destroyComment(Request $request, ShowcasePost $showcase, ShowcaseComment $comment): RedirectResponse
    {
        abort_unless(ShowcasePost::whereKey($showcase->id)->where('status', 'published')->visibleTo($request->user())->exists(), 404);
        abort_if($comment->showcase_post_id !== $showcase->id, 404);
        abort_unless(
            $comment->user_id === $request->user()->id || $request->user()->role === 'admin',
            403,
        );

        $comment->delete();
        $showcase->update(['comments_count' => $showcase->comments()->count()]);

        return redirect()
            ->route('ai-plus.sharing-showcase.show', $showcase)
            ->with('success', 'Comment deleted.')
            ->withFragment('comments');
    }

    public function use(Request $request, ShowcasePost $showcase, KnowledgeService $knowledgeService): RedirectResponse
    {
        abort_unless(ShowcasePost::whereKey($showcase->id)->where('status', 'published')->visibleTo($request->user())->exists(), 404);
        $showcase->load('sourceAgent');

        if (! $showcase->sourceAgent?->is_shared) {
            return back()->withErrors(['showcase' => 'Showcase này chưa có agent để sử dụng.']);
        }

        $source = $showcase->sourceAgent;

        if ($source->user_id === $request->user()->id) {
            return redirect()->route('ai-plus.agent-workspace.index', ['agent_id' => $source->id])
                ->with('success', 'This is your agent. Continue in Agent Workspace.');
        }

        if ($source->sharing_access !== 'copy') {
            $created = $this->recordUse($showcase, $request->user()->id);
            if ($created) {
                $showcase->increment('uses_count');
            }

            return redirect()->route('ai-plus.agent-workspace.index', ['agent_id' => $source->id])
                ->with('success', $created
                    ? 'You can now use this shared agent.'
                    : 'You are already using this agent. Continue in Agent Workspace.');
        }

        $existingCopy = $request->user()->agents()
            ->where('copied_from_agent_id', $source->id)
            ->first();
        if ($existingCopy) {
            return redirect()->route('ai-plus.agent-workspace.index', ['agent_id' => $existingCopy->id])
                ->with('success', 'You have already added this agent. Continue editing it in My Agents.');
        }

        try {
            $knowledgeService->assertSharedKnowledgeAvailable($source);
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['showcase' => $exception->getMessage()]);
        }

        try {
            $agent = $request->user()->agents()->create([
                'copied_from_agent_id' => $source->id,
                'title' => $source->title,
                'description' => $source->description,
                'category_group' => $source->category_group,
                'category' => $source->category,
                'system_prompt' => $source->system_prompt,
                'is_shared' => false,
            ]);
        } catch (QueryException) {
            $existingCopy = $request->user()->agents()
                ->where('copied_from_agent_id', $source->id)
                ->firstOrFail();

            return redirect()->route('ai-plus.agent-workspace.index', ['agent_id' => $existingCopy->id])
                ->with('success', 'You have already added this agent. Continue editing it in My Agents.');
        }
        try {
            $knowledgeService->copySharedKnowledge($source, $agent);
        } catch (\RuntimeException $exception) {
            $knowledgeService->deleteAgentKnowledge($agent->user_id, $agent->id);
            $agent->delete();

            return back()->withErrors(['showcase' => 'This agent could not be copied completely. Please try again or contact the owner.']);
        }
        if ($this->recordUse($showcase, $request->user()->id)) {
            $showcase->increment('uses_count');
        }

        return redirect()->route('ai-plus.agent-workspace.index', ['agent_id' => $agent->id]);
    }

    public function removeUse(Request $request, ShowcasePost $showcase): RedirectResponse
    {
        $use = ShowcaseUse::query()
            ->where('showcase_post_id', $showcase->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $use->delete();

        return redirect()->route('ai-plus.agent-workspace.agents.index')
            ->with('success', 'Shared agent removed from My Agents. Your conversations were kept.');
    }

    private function badgeFor(ShowcasePost $post): ?string
    {
        if ($post->uses_count >= 20) {
            return '⭐ Popular';
        }

        return $post->published_at?->greaterThanOrEqualTo(now()->subDays(7)) ? 'New' : null;
    }

    private function recordUse(ShowcasePost $showcase, int $userId): bool
    {
        try {
            $use = ShowcaseUse::query()->firstOrCreate([
                'showcase_post_id' => $showcase->id,
                'user_id' => $userId,
            ]);
        } catch (QueryException) {
            // The unique index means another concurrent request recorded it first.
            return false;
        }

        return $use->wasRecentlyCreated;
    }
}
