<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\ShowcasePost;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ShowcaseController extends Controller
{
    private const GALLERY_AGENTS = [
        1 => 'Trợ lý rà soát chi phí',
        2 => 'CD – Trợ lý rà soát hóa đơn đầu vào',
        3 => 'GD AI Assistant – Trợ lý AI hỗ trợ quản lý và điều hành công tác Cơ sở vật chất',
        4 => 'Trợ lý định hình ca tham vấn học đường LSTS WbC',
        5 => 'Trợ lý soạn thông báo cuộc thi',
        6 => 'PD – Trợ lý nhân viên thư viện',
        7 => 'Trợ lý thư viện thông minh',
        8 => 'Trợ lý giáo dục hành vi học sinh',
        9 => 'Chương trình ACES',
        10 => 'AM – Trợ lý tra cứu quy định hội họp',
        11 => 'HIHI – Trợ lý hỗ trợ nội bộ dành cho Giáo viên và Nhân viên',
        12 => 'Trợ lý dinh dưỡng học đường',
    ];

    public function index(Request $request)
    {
        $query = ShowcasePost::with('tags', 'author');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $sort = $request->get('sort', 'newest');
        match ($sort) {
            'oldest' => $query->oldest(),
            'popular' => $query->orderByDesc('views_count'),
            'alpha' => $query->orderBy('title'),
            default => $query->latest(),
        };

        $showcases = $query->paginate(15)->withQueryString();
        $statuses = ['pending' => 'Pending review', 'draft' => 'Draft', 'published' => 'Published', 'rejected' => 'Rejected'];

        return view('admin.showcases.index', compact('showcases', 'statuses'));
    }

    public function galleryVotingResults(): View
    {
        $votes = DB::table('showcase_gallery_votes');
        $counts = (clone $votes)->selectRaw('agent_number, COUNT(*) AS heart_count')
            ->selectSub((clone $votes)->selectRaw('COUNT(DISTINCT user_id)'), 'participant_count')
            ->groupBy('agent_number')->get()->keyBy('agent_number');

        $results = collect(self::GALLERY_AGENTS)
            ->map(fn (string $name, int $number): array => [
                'number' => $number,
                'name' => $name,
                'hearts' => (int) ($counts->get($number)->heart_count ?? 0),
            ])
            ->sortBy([['hearts', 'desc'], ['number', 'asc']])->values();

        return view('admin.showcases.gallery-voting-results', [
            'results' => $results,
            'totalHearts' => $results->sum('hearts'),
            'participants' => (int) ($counts->first()->participant_count ?? 0),
        ]);
    }

    public function create()
    {
        return view('admin.showcases.create');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'department' => 'nullable|string|max:100',
            'status' => 'required|in:draft,pending,published,rejected',
            'author_id' => 'nullable|exists:users,id',
        ]);

        $data['author_id'] = $data['author_id'] ?? auth()->id();
        $data['department'] = $data['department'] ?? auth()->user()?->department ?? 'General';
        $data['published_at'] = $data['status'] === 'published' ? now() : null;

        $showcase = ShowcasePost::create($data);
        AdminAuditLog::record('showcase.created', $showcase, ['status' => $showcase->status]);

        return redirect()->route('admin.showcases.index')->with('success', 'Showcase created successfully.');
    }

    public function edit(ShowcasePost $showcase)
    {
        return view('admin.showcases.edit', compact('showcase'));
    }

    public function update(Request $request, ShowcasePost $showcase)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'department' => 'nullable|string|max:100',
            'status' => 'required|in:draft,pending,published,rejected',
        ]);

        $data['published_at'] = $data['status'] === 'published'
            ? ($showcase->published_at ?? now())
            : null;

        $showcase->update($data);
        AdminAuditLog::record('showcase.updated', $showcase, ['status' => $showcase->status]);

        return redirect()->route('admin.showcases.index')->with('success', 'Showcase updated successfully.');
    }

    public function destroy(ShowcasePost $showcase)
    {
        AdminAuditLog::record('showcase.deleted', $showcase, ['title' => $showcase->title]);
        $showcase->delete();

        return redirect()->route('admin.showcases.index')->with('success', 'Showcase deleted successfully.');
    }
}
