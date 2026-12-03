<?php

namespace App\Http\Controllers;

use App\Models\AgentTemplate;
use App\Models\AppSetting;
use App\Models\PromptLibraryPrompt;
use App\Models\ShowcasePost;
use App\Support\HomepageQuotes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\View\View;

class AiPlusController extends Controller
{
    private const HOMEPAGE_QUOTE_COOKIE = 'lsts_ai_plus_quote';

    public function index(Request $request): View
    {
        // Số liệu thật từ DB cho các mục thống kê (không còn mock).
        $publishedShowcases = ShowcasePost::where('status', 'published')->visibleTo(request()->user());
        $departmentsSharing = (clone $publishedShowcases)->whereNotNull('department')->distinct('department')->count('department');
        $totalPrompts = PromptLibraryPrompt::where('status', 'published')->count();
        $totalTemplates = AgentTemplate::where('status', 'published')->count();

        $createCards = [
            [
                'icon' => 'AW',
                'title' => 'Agent Workspace',
                'description' => "Build, test, and run your own AI agents and automations — connected securely to the school's approved AI tool.",
                'ctaLabel' => 'Open workspace',
                'url' => route('ai-plus.agent-workspace.index'),
            ],
            [
                'icon' => 'PL',
                'title' => 'Prompt Library',
                'description' => 'Ready-to-use prompts for common tasks, organized by role and subject. Copy, tweak, and go.',
                'strip' => [$totalPrompts.' prompts ready'],
                'ctaLabel' => 'Browse prompts',
                'url' => route('ai-plus.prompt-library.index'),
            ],
            [
                'icon' => 'AT',
                'title' => 'Agent Templates',
                'description' => 'Pre-built agents you can clone and customize, instead of starting from a blank page.',
                'strip' => [$totalTemplates.' templates'],
                'ctaLabel' => 'View templates',
                'url' => route('ai-plus.agent-templates.index'),
            ],
        ];

        $communityCards = [
            [
                'icon' => 'SH',
                'title' => 'Sharing & Showcase',
                'description' => 'Browse agents and AI projects built by colleagues across LSTS. Leave a comment, ask how it works, or get inspired for your own.',
                'strip' => [
                    $departmentsSharing.' departments',
                    $publishedShowcases->count().' showcases',
                    'Open for feedback',
                ],
                'ctaLabel' => 'Explore showcase',
                'url' => route('ai-plus.sharing-showcase.index'),
            ],
            [
                'icon' => 'SU',
                'title' => 'Support',
                'description' => 'Something not working, or not sure where to start? Report an issue, ask a question, or request a new feature.',
                'strip' => [],
                'ctaLabel' => 'Get help',
                'url' => route('ai-plus.support.index'),
            ],
        ];

        $guidanceCards = [
            [
                'icon' => 'PG',
                'title' => 'AI Policy & Guidelines',
                'description' => "What's allowed, what isn't, and how to keep student and parent data safe when using AI at LSTS.",
                'ctaLabel' => 'Read the policy',
                'url' => route('ai-plus.ai-policy.index'),
            ],
            [
                'icon' => 'MU',
                'title' => 'My Usage',
                'description' => 'See your own AI activity — agents created, prompts run, and where your time has been saved.',
                'ctaLabel' => 'View my activity',
                'url' => route('ai-plus.my-usage.index'),
            ],
            [
                'icon' => 'GD',
                'title' => 'AI+ Guides',
                'description' => 'Find your way around AI+ or follow a step-by-step guide to create your first Agent.',
                'resources' => [
                    ['slug' => 'user-guide', 'label' => 'Read the User Guide'],
                    ['slug' => 'tutorial', 'label' => 'Follow the Tutorial'],
                ],
            ],
        ];

        $previousQuoteId = $request->cookie(self::HOMEPAGE_QUOTE_COOKIE);
        $homepageQuote = HomepageQuotes::choose(is_string($previousQuoteId) ? $previousQuoteId : null);
        Cookie::queue(self::HOMEPAGE_QUOTE_COOKIE, $homepageQuote['id'], 0, '/ai-plus');

        return view('ai-plus.index', [
            'homepageQuote' => $homepageQuote,
            'createCards' => $createCards,
            'communityCards' => $communityCards,
            'guidanceCards' => $guidanceCards,
            'totalPrompts' => $totalPrompts,
            'totalTemplates' => $totalTemplates,
            'viewingAs' => 'Teacher / Staff', // sau này lấy từ auth()->user()->role
            'guideEnabled' => AppSetting::boolean('ai_plus_homepage_guide_enabled'),
        ]);
    }
}
