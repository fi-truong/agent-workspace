<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\KnowledgeChunk;
use App\Services\Guardrail\RegexPiiFilter;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory as SpreadsheetIOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use PhpOffice\PhpWord\PhpWord;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

class KnowledgeService
{
    // Giữ nguyên ảnh + csv (đã thêm trước đó) — KHÔNG bỏ.
    public const ALLOWED_EXTENSIONS = ['txt', 'csv', 'md', 'html', 'pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'png', 'jpg', 'jpeg', 'gif', 'webp'];

    /**
     * File types accepted as direct attachments in a chat message.
     * Images use the separate multimodal chat path and are not included here.
     */
    public const CHAT_CODE_EXTENSIONS = [
        'js', 'jsx', 'mjs', 'cjs', 'css', 'ts', 'tsx', 'json', 'xml', 'md', 'php', 'py', 'java', 'sql',
        'yaml', 'yml', 'sh', 'bash', 'c', 'h', 'cpp', 'hpp', 'cs', 'go', 'rb',
    ];

    public const CHAT_DOCUMENT_EXTENSIONS = ['txt', 'csv', 'html', ...self::CHAT_CODE_EXTENSIONS, 'pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx'];

    public const MAX_HTML_CODE_CONTEXT_CHARS = 20_000;

    public const MAX_SOURCE_CODE_CONTEXT_CHARS = 20_000;

    /** @var array<int, string> */
    private const OCR_IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp'];

    private const MAX_EMBEDDED_OFFICE_IMAGES_FOR_OCR = 5;

    private ?string $ocrBinary = null;

    private bool $ocrBinaryResolved = false;

    public function __construct(
        private readonly RegexPiiFilter $piiFilter,
        private readonly EmbeddingService $embeddingService,
    ) {}

    /**
     * @param  array<int, UploadedFile>  $files
     * @return array<int, array{path: string, original_name: string}>
     */
    public function saveFiles(array $files, int $userId, int $agentId): array
    {
        $saved = [];

        foreach ($files as $file) {
            $extension = strtolower($file->getClientOriginalExtension());

            if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
                continue;
            }

            $relativeDir = $userId.'/'.$agentId;
            // Fileinfo may identify Markdown as plain text or HTML. Preserve .md for extraction.
            $storedPath = $extension === 'md'
                ? $file->storeAs($relativeDir, Str::random(40).'.md', 'knowledge')
                : $file->store($relativeDir, 'knowledge');

            if ($storedPath === false) {
                Log::warning('Failed to store knowledge file', [
                    'user_id' => $userId,
                    'agent_id' => $agentId,
                    'name' => $file->getClientOriginalName(),
                ]);

                continue;
            }

            $saved[] = [
                'path' => $storedPath,
                'original_name' => $file->getClientOriginalName(),
            ];
        }

        return $saved;
    }

    public function deleteAgentKnowledge(int $userId, int $agentId): void
    {
        Storage::disk('knowledge')->deleteDirectory($userId.'/'.$agentId);
        KnowledgeChunk::where('agent_id', $agentId)->delete();
    }

    /** Copy explicitly shared Knowledge files into a recipient-owned Agent and index its RAG context. */
    public function copySharedKnowledge(Agent $source, Agent $recipient): void
    {
        $this->assertSharedKnowledgeAvailable($source);

        if ($source->sharing_access !== 'copy' || $source->knowledge_files === []) {
            return;
        }

        $disk = Storage::disk('knowledge');
        $copied = [];

        foreach ($source->knowledge_files as $file) {
            $sourcePath = $file['path'] ?? '';
            if ($sourcePath === '' || ! $disk->exists($sourcePath)) {
                continue;
            }

            $extension = pathinfo($sourcePath, PATHINFO_EXTENSION);
            $destinationPath = $recipient->user_id.'/'.$recipient->id.'/'.Str::uuid().($extension !== '' ? '.'.$extension : '');
            if (! $disk->copy($sourcePath, $destinationPath)) {
                Log::warning('Failed to copy shared knowledge file', [
                    'source_agent_id' => $source->id,
                    'recipient_agent_id' => $recipient->id,
                    'path' => $sourcePath,
                ]);

                foreach ($copied as $copiedFile) {
                    $disk->delete($copiedFile['path']);
                }

                throw new \RuntimeException('A shared Knowledge file could not be copied.');
            }

            $copied[] = [
                'path' => $destinationPath,
                'original_name' => $file['original_name'] ?? basename($sourcePath),
            ];
        }

        if ($copied === []) {
            return;
        }

        $recipient->update(['knowledge' => json_encode($copied)]);
        $this->indexAgent($recipient->fresh());
    }

    /** Ensure a copyable shared Agent will not produce an incomplete Knowledge clone. */
    public function assertSharedKnowledgeAvailable(Agent $source): void
    {
        if ($source->sharing_access !== 'copy') {
            return;
        }

        $disk = Storage::disk('knowledge');
        foreach ($source->knowledge_files as $file) {
            $path = $file['path'] ?? '';
            if ($path === '' || ! $disk->exists($path)) {
                throw new \RuntimeException('This agent’s shared knowledge is unavailable; please contact the owner.');
            }
        }
    }

    /**
     * RAG — index toàn bộ Knowledge của agent: xoá chunk cũ, đọc lại file, cắt nhỏ + embed + lưu.
     * Gọi lại mỗi khi file Knowledge thay đổi.
     */
    public function indexAgent(Agent $agent): void
    {
        KnowledgeChunk::where('agent_id', $agent->id)->delete();

        $files = $agent->knowledge_files;

        if ($files === []) {
            return;
        }

        $chunkTexts = [];
        $chunkMeta = [];

        foreach ($files as $file) {
            $text = $this->extractText($file['path'], $agent->user_id, $agent->id);

            if (! $text) {
                continue;
            }

            // Filter PII trước khi chunk/embed.
            $text = $this->piiFilter->filter($text)['filtered'];

            $chunks = $this->chunkText(
                $text,
                (int) config('openai.rag_chunk_chars'),
                (int) config('openai.rag_chunk_overlap'),
            );

            foreach ($chunks as $i => $chunkText) {
                $chunkTexts[] = $chunkText;
                $chunkMeta[] = [
                    'source_file' => $file['original_name'],
                    'chunk_index' => $i,
                ];
            }
        }

        if ($chunkTexts === []) {
            return;
        }

        // Một request batch cho toàn bộ đoạn giúp lập chỉ mục nhanh và tiết kiệm hơn.
        // Nếu API embeddings chưa được cấp quyền hoặc lỗi tạm thời, vẫn lưu text và
        // retrieveContext() sẽ tự động dùng keyword RAG.
        $embeddings = $this->embeddingService->embedBatch($chunkTexts);
        $hasEmbeddings = count($embeddings) === count($chunkTexts)
            && collect($embeddings)->every(fn ($embedding) => is_array($embedding) && $embedding !== []);

        foreach ($chunkTexts as $i => $chunkText) {
            KnowledgeChunk::create([
                'agent_id' => $agent->id,
                'source_file' => $chunkMeta[$i]['source_file'],
                'chunk_index' => $chunkMeta[$i]['chunk_index'],
                'content' => $chunkText,
                'embedding' => $hasEmbeddings ? $embeddings[$i] : [],
            ]);
        }

        Log::info('Knowledge indexed for agent', [
            'agent_id' => $agent->id,
            'chunk_count' => count($chunkTexts),
            'strategy' => $hasEmbeddings ? 'semantic' : 'keyword',
        ]);
    }

    /**
     * RAG — lấy các đoạn liên quan nhất đến câu hỏi hiện tại.
     */
    public function retrieveContext(Agent $agent, string $query, ?int $topK = null): string
    {
        // Preserve the original retrieval contract for callers that only need
        // the best chunks. Scope labelling uses retrieveContextResult() below.
        $topK ??= (int) config('openai.rag_top_k', 4);
        $chunks = KnowledgeChunk::where('agent_id', $agent->id)->get();
        if ($chunks->isEmpty()) {
            return '';
        }

        $semanticChunks = $chunks->filter(fn (KnowledgeChunk $chunk) => $chunk->embedding !== []);
        $queryEmbedding = $semanticChunks->isEmpty() ? [] : $this->embeddingService->embed($query);
        $scored = $queryEmbedding !== [] && $semanticChunks->isNotEmpty()
            ? $semanticChunks->map(fn (KnowledgeChunk $chunk) => [
                'chunk' => $chunk,
                'score' => $this->embeddingService->cosineSimilarity($queryEmbedding, $chunk->embedding),
            ])->sortByDesc('score')->take($topK)
            : $this->rankKeywordChunks($chunks->all(), $query, $topK);

        if ($scored->isEmpty()) {
            return '';
        }

        $parts = $scored->map(function ($item) {
            $chunk = is_array($item) ? $item['chunk'] : $item;

            return "[Trích từ file: {$chunk->source_file}]\n{$chunk->content}\n[/Trích]";
        })->values()->all();

        return "=== KNOWLEDGE (đoạn liên quan nhất đến câu hỏi, RAG) ===\n\n".implode("\n\n", $parts);
    }

    /**
     * Retrieve Agent Knowledge together with a conservative relevance signal.
     * The signal is intentionally only conclusive for indexed content: when
     * indexing has not completed, callers may retain the legacy full-file
     * fallback instead of incorrectly warning the user.
     *
     * @return array{context: string, has_indexed_knowledge: bool, is_relevant: bool}
     */
    public function retrieveContextResult(Agent $agent, string $query, ?int $topK = null): array
    {
        $topK ??= (int) config('openai.rag_top_k', 4);

        $chunks = KnowledgeChunk::where('agent_id', $agent->id)->get();

        if ($chunks->isEmpty()) {
            return ['context' => '', 'has_indexed_knowledge' => false, 'is_relevant' => false];
        }

        $semanticChunks = $chunks->filter(fn (KnowledgeChunk $chunk) => $chunk->embedding !== []);
        $queryEmbedding = $semanticChunks->isEmpty() ? [] : $this->embeddingService->embed($query);

        if ($queryEmbedding !== [] && $semanticChunks->isNotEmpty()) {
            $scored = $semanticChunks->map(fn (KnowledgeChunk $chunk) => [
                'chunk' => $chunk,
                'score' => $this->embeddingService->cosineSimilarity($queryEmbedding, $chunk->embedding),
            ])->sortByDesc('score')->take($topK);
            $isRelevant = (float) data_get($scored->first(), 'score', 0) >= (float) config('openai.rag_relevance_threshold', 0.32);
        } else {
            $scored = $this->rankKeywordChunks($chunks->all(), $query, $topK);
            $isRelevant = (int) data_get($scored->first(), 'score', 0) > 0;
        }

        if ($scored->isEmpty() || ! $isRelevant) {
            return ['context' => '', 'has_indexed_knowledge' => true, 'is_relevant' => false];
        }

        $parts = $scored->map(function ($item) {
            $chunk = is_array($item) ? $item['chunk'] : $item;

            return "[Trích từ file: {$chunk->source_file}]\n{$chunk->content}\n[/Trích]";
        })->values()->all();

        return [
            'context' => "=== KNOWLEDGE (đoạn liên quan nhất đến câu hỏi, RAG) ===\n\n".implode("\n\n", $parts),
            'has_indexed_knowledge' => true,
            'is_relevant' => true,
        ];
    }

    /**
     * Check whether a question has a meaningful overlap with the Agent's own
     * system-prompt scope. Generic instructions such as "be helpful" are not
     * treated as a scope, because they should not suppress a source notice.
     *
     * @return bool|null true = related, false = outside a defined scope,
     *                   null = prompt does not define a clear scope
     */
    public function promptScopeMatches(?string $systemPrompt, string $query): ?bool
    {
        $scopeTokens = $this->scopeTokens((string) $systemPrompt);
        if (count($scopeTokens) < 2) {
            return null;
        }

        $queryTokens = $this->scopeTokens($query);
        if ($queryTokens === []) {
            // The Agent has an explicit domain, while the question contains
            // only generic wording (for example, "do this math problem").
            // Treat it as outside that domain rather than silently assuming
            // the prompt is relevant.
            return false;
        }

        $matches = [];
        foreach ($queryTokens as $queryToken) {
            foreach ($scopeTokens as $scopeToken) {
                if ($queryToken === $scopeToken) {
                    $matches[$queryToken] = true;

                    continue;
                }

                // A small stem-like comparison keeps common forms such as
                // "budget"/"budgets" and "recommend"/"recommendation"
                // useful without needing a language-specific stemmer.
                if (mb_strlen($queryToken) >= 5 && mb_strlen($scopeToken) >= 5
                    && (str_starts_with($queryToken, $scopeToken) || str_starts_with($scopeToken, $queryToken))) {
                    $matches[$queryToken] = true;
                }
            }
        }

        // A long specific term (budget, allowance, recommendation…) is
        // meaningful on its own. Short Vietnamese words are often ambiguous
        // across domains, so require at least two independent matches.
        return collect(array_keys($matches))->contains(fn (string $term): bool => mb_strlen($term) >= 5)
            || count($matches) >= 2;
    }

    /**
     * RAG không lưu trạng thái cho tài liệu đính kèm trực tiếp trong một lượt chat.
     * Chỉ các đoạn phù hợp với câu hỏi được đưa vào prompt, còn file gốc không lưu lại.
     */
    public function retrieveInlineContext(string $text, string $query, string $sourceFile, ?int $topK = null): string
    {
        $topK ??= (int) config('openai.rag_top_k', 4);
        $chunks = $this->chunkText(
            $text,
            (int) config('openai.rag_chunk_chars'),
            (int) config('openai.rag_chunk_overlap'),
        );

        if ($chunks === []) {
            return '';
        }

        // Trực tiếp embed câu hỏi + các đoạn trong một request; không lưu tệp của chat.
        $vectors = $this->embeddingService->embedBatch([$query, ...$chunks]);
        $hasEmbeddings = count($vectors) === count($chunks) + 1
            && $vectors[0] !== []
            && collect(array_slice($vectors, 1))->every(fn ($embedding) => $embedding !== []);

        if ($hasEmbeddings) {
            $queryVector = $vectors[0];
            $ranked = array_map(fn (string $chunk, int $index): array => [
                'content' => $chunk,
                'score' => $this->embeddingService->cosineSimilarity($queryVector, $vectors[$index + 1]),
            ], $chunks, array_keys($chunks));
            usort($ranked, fn (array $left, array $right): int => $right['score'] <=> $left['score']);
        } else {
            $ranked = $this->rankKeywordTextChunks($chunks, $query, $topK);
        }

        $parts = array_slice($ranked, 0, $topK);

        return implode("\n\n", array_map(
            fn (array $chunk): string => "[Trích từ file: {$sourceFile}]\n{$chunk['content']}\n[/Trích]",
            $parts,
        ));
    }

    /**
     * @return array<int, string>
     */
    private function queryTokens(string $query): array
    {
        $stopWords = ['của', 'và', 'là', 'có', 'cho', 'theo', 'với', 'một', 'những', 'để', 'trong', 'từ', 'không', 'được', 'cần', 'này', 'đó', 'các', 'vào', 'trên', 'bởi', 'đã', 'sẽ', 'tôi', 'bạn', 'anh', 'chị', 'em', 'the', 'of', 'and', 'is', 'to', 'in', 'for', 'with', 'on', 'at', 'not', 'have', 'be'];
        $tokens = (array) preg_split('/[\s,.;:!?\/|()\[\]{}]+/u', mb_strtolower($query));

        return array_values(array_filter(
            array_diff(array_filter($tokens), $stopWords),
            // A bare number is a poor relevance signal: a budget document
            // naturally contains many numbers, so it made generic requests
            // such as "solve 2 + 2" look like they came from that Knowledge.
            fn (string $token): bool => preg_match('/\p{L}{2,}/u', $token) === 1,
        ));
    }

    /** @return array<int, string> */
    private function scopeTokens(string $text): array
    {
        $genericAgentWords = [
            'assistant', 'assist', 'answer', 'answers', 'question', 'questions', 'help', 'helpful',
            'user', 'users', 'staff', 'school', 'work', 'workplace', 'information', 'task', 'tasks',
            'bạn', 'trợ', 'lý', 'giúp', 'người', 'dùng', 'trả', 'lời', 'câu', 'hỏi', 'cung', 'cấp',
            'trường', 'công', 'việc', 'thông', 'tin', 'nhiệm', 'vụ', 'yêu', 'cầu', 'hướng', 'dẫn',
            // These are common instruction/math words, not an Agent domain.
            // In particular, "toán" also occurs in "thanh toán" in budget
            // prompts, but must not make a general school math question match.
            'làm', 'bài', 'toán', 'giải', 'tạo', 'viết', 'đọc', 'xem', 'cho', 'đây', 'này',
            'thiết', 'kế', 'về', 'lượng',
        ];

        return array_values(array_diff($this->queryTokens($text), $genericAgentWords));
    }

    /**
     * @param  array<int, KnowledgeChunk>  $chunks
     * @return Collection<int, array{chunk: KnowledgeChunk, score: int}>
     */
    private function rankKeywordChunks(array $chunks, string $query, int $topK): Collection
    {
        $tokens = $this->queryTokens($query);

        if ($tokens === []) {
            return collect($chunks)->take($topK)->map(fn (KnowledgeChunk $chunk) => ['chunk' => $chunk, 'score' => 0]);
        }

        return collect($chunks)->map(function (KnowledgeChunk $chunk) use ($tokens) {
            $lower = mb_strtolower($chunk->content);
            $score = array_sum(array_map(fn (string $token) => mb_substr_count($lower, $token), $tokens));

            return ['chunk' => $chunk, 'score' => $score];
        })->sortByDesc('score')->take($topK);
    }

    /**
     * @param  array<int, string>  $chunks
     * @return array<int, array{content: string, score: int}>
     */
    private function rankKeywordTextChunks(array $chunks, string $query, int $topK): array
    {
        $tokens = $this->queryTokens($query);
        $ranked = array_map(function (string $chunk) use ($tokens): array {
            $lower = mb_strtolower($chunk);
            $score = array_sum(array_map(fn (string $token) => mb_substr_count($lower, $token), $tokens));

            return ['content' => $chunk, 'score' => $score];
        }, $chunks);
        usort($ranked, fn (array $left, array $right): int => $right['score'] <=> $left['score']);

        return array_slice($ranked, 0, $topK);
    }

    /**
     * FALLBACK — đọc nguyên văn toàn bộ file (giữ hành vi cũ). Dùng khi RAG chưa index / embed lỗi.
     *
     * @param  array<int, array{path: string, original_name: string}>|null  $files
     */
    public function buildContext(?array $files, int $userId, int $agentId): string
    {
        if ($files === null || $files === []) {
            return '';
        }

        $parts = [];
        $total = 0;
        $maxContext = 40000;

        foreach ($files as $file) {
            $path = $file['path'];
            $originalName = $file['original_name'];

            if (! $path) {
                continue;
            }

            if ($total >= $maxContext) {
                break;
            }

            $text = $this->extractText($path, $userId, $agentId);

            if (! $text) {
                continue;
            }

            $text = Str::limit($text, 20000);
            $text = $this->piiFilter->filter($text)['filtered'];

            $remaining = $maxContext - $total;
            if (mb_strlen($text) > $remaining) {
                $text = mb_substr($text, 0, $remaining);
            }

            $total += mb_strlen($text);
            $parts[] = "[Kiến thức từ file: {$originalName}]\n{$text}\n[/Kiến thức từ file]";
        }

        if (count($parts) === 0) {
            return '';
        }

        return "=== KNOWLEDGE (thông tin tham khảo từ các file đã upload) ===\n\n".implode("\n\n", $parts);
    }

    /**
     * Cắt text thành các đoạn ~$chunkChars ký tự, chồng lấn $overlapChars giữa 2 đoạn liền kề,
     * cắt tại khoảng trắng gần nhất để không đứt giữa từ.
     *
     * @return array<int, string>
     */
    public function chunkText(string $text, int $chunkChars, int $overlapChars): array
    {
        $text = trim($text);

        if ($text === '') {
            return [];
        }

        $chunks = [];
        $length = mb_strlen($text);
        $start = 0;

        while ($start < $length) {
            $end = min($start + $chunkChars, $length);

            if ($end < $length) {
                $slice = mb_substr($text, $start, $end - $start);
                $lastSpace = mb_strrpos($slice, ' ');

                if ($lastSpace !== false && $lastSpace > 0) {
                    $end = $start + $lastSpace;
                }
            }

            $chunk = trim(mb_substr($text, $start, $end - $start));

            if ($chunk !== '') {
                $chunks[] = $chunk;
            }

            if ($end >= $length) {
                break;
            }

            $start = max($end - $overlapChars, $start + 1);
        }

        return $chunks;
    }

    public function extractText(string $path, int $userId, int $agentId): string
    {
        $disk = Storage::disk('knowledge');

        if (! $disk->exists($path)) {
            Log::warning('Knowledge file missing on disk', [
                'user_id' => $userId,
                'agent_id' => $agentId,
                'path' => $path,
            ]);

            return '';
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        try {
            return match ($extension) {
                'txt', 'csv' => $disk->get($path) ?: '',
                'md' => $this->sourceCodeForPiiScan($disk->get($path) ?? ''),
                // Agent Knowledge treats HTML as source so the agent can answer
                // code-editing questions without ever executing the document.
                'html' => $this->htmlSourceForCode($disk->get($path) ?: ''),
                'pdf' => $this->readPdf($disk, $path),
                'doc', 'docx' => $this->readWord($disk, $path),
                'ppt', 'pptx' => $this->readPresentation($disk, $path),
                'xls', 'xlsx' => $this->readExcel($disk, $path),
                'png', 'jpg', 'jpeg', 'gif', 'webp' => $this->ocrImage($disk->get($path) ?: '', $extension, $path),
                default => '',
            };
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $e) {
            Log::error('Failed to extract text from knowledge file', [
                'user_id' => $userId,
                'agent_id' => $agentId,
                'path' => $path,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return '';
        }
    }

    /**
     * Trich text tu noi dung file tho (base64-decoded) - dung cho tai lieu dinh kem truc tiep
     * trong o chat cua Agent Workspace. Khac voi extractText() o tren: khong doc tu disk
     * "knowledge" (khong gan voi 1 Agent cu the), chi nhan binary content + extension.
     */
    public function extractTextFromBinary(string $binary, string $extension): string
    {
        return app(ChatPerformance::class)->measure('document_read', fn (): string => $this->extractDocumentText($binary, $extension));
    }

    public function previewKnowledgeText(string $binary, string $extension): string
    {
        if ($extension === 'md') {
            return $this->sourceCodeForPiiScan($binary);
        }

        if (in_array($extension, self::OCR_IMAGE_EXTENSIONS, true)) {
            return $this->ocrImage($binary, $extension, 'Agent Builder preview');
        }

        if ($extension === 'pdf') {
            return app(PdfTextExtractor::class)->extract($binary) ?: $this->extractScannedPdfText($binary);
        }

        return $this->extractTextFromBinary($binary, $extension);
    }

    private function extractDocumentText(string $binary, string $extension): string
    {
        $extension = strtolower($extension);

        if (! in_array($extension, self::CHAT_DOCUMENT_EXTENSIONS, true)) {
            return '';
        }

        if ($extension === 'txt' || $extension === 'csv') {
            return $binary;
        }

        if (in_array($extension, self::CHAT_CODE_EXTENSIONS, true)) {
            return $this->sourceCodeForEditing($binary);
        }

        if ($extension === 'html') {
            return $this->htmlToText($binary);
        }

        if (in_array($extension, self::OCR_IMAGE_EXTENSIONS, true)) {
            return $this->ocrImage($binary, $extension, 'direct-upload');
        }

        if ($extension === 'pdf') {
            return app(PdfTextExtractor::class)->extract($binary);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'chat_doc_');

        if ($tmp === false) {
            return '';
        }

        file_put_contents($tmp, $binary);

        try {
            return match ($extension) {
                'doc', 'docx' => $this->readWordFile($tmp, $extension),
                'xls', 'xlsx' => $this->renderSpreadsheetText(SpreadsheetIOFactory::load($tmp)),
                'ppt', 'pptx' => $this->readPresentationFile($tmp, $extension),
                default => '',
            };
        } catch (Throwable $e) {
            Log::error('Failed to extract text from chat document', [
                'extension' => $extension,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return '';
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * A useful, format-specific explanation for a file that produced no
     * extractable content. This is intentionally not an exception detail: it
     * is safe to show to end users.
     */
    public function unreadableDocumentHint(string $extension): string
    {
        return match (strtolower($extension)) {
            'pdf' => 'PDF này không có văn bản có thể chọn. Có thể là bản scan, bị bảo vệ bằng mật khẩu hoặc file bị hỏng.',
            'doc', 'docx' => 'Tài liệu Word này không có văn bản có thể trích xuất. Có thể chỉ chứa ảnh scan, bị bảo vệ hoặc file bị hỏng.',
            'ppt', 'pptx' => 'Bản trình chiếu này không có văn bản có thể trích xuất. Có thể chỉ chứa ảnh scan, bị bảo vệ hoặc file bị hỏng.',
            'xls', 'xlsx' => 'Bảng tính này không có ô dữ liệu có thể đọc, hoặc file bị bảo vệ/hỏng.',
            default => 'Không tìm thấy nội dung văn bản có thể đọc trong tệp này.',
        };
    }

    /**
     * Extract readable content from a saved HTML page without ever rendering or
     * executing it. This keeps scripts, event handlers, and embedded content out
     * of both the browser and the model context.
     */
    /**
     * OCR an image locally for Agent Knowledge. Image bytes never leave this
     * server; only the extracted text is passed through the existing PII
     * filter and RAG index flow.
     */
    private function ocrImage(string $binary, string $extension, string $source): string
    {
        if ($binary === '' || ($binaryPath = $this->resolveOcrBinary()) === null) {
            if ($binary !== '') {
                Log::warning('Skipping Knowledge image OCR because Tesseract is unavailable', [
                    'source' => $source,
                ]);
            }

            return '';
        }

        $temporary = tempnam(sys_get_temp_dir(), 'knowledge_ocr_');
        if ($temporary === false) {
            return '';
        }

        $imagePath = $temporary.'.'.$extension;
        @rename($temporary, $imagePath);
        file_put_contents($imagePath, $binary);

        try {
            $process = new Process([
                $binaryPath,
                $imagePath,
                'stdout',
                '-l', (string) config('openai.knowledge_ocr_languages', 'vie+eng'),
                '--psm', '3',
            ]);
            $process->setTimeout(max(5, min((int) config('openai.knowledge_ocr_timeout', 30), 60)));
            $process->run();

            if (! $process->isSuccessful()) {
                Log::warning('Knowledge image OCR failed', [
                    'source' => $source,
                    'exit_code' => $process->getExitCode(),
                ]);

                return '';
            }

            $output = trim($process->getOutput());
            $maximumCharacters = max(1, (int) config('openai.knowledge_ocr_max_chars', 60_000));
            if (mb_strlen($output) > $maximumCharacters) {
                return mb_substr($output, 0, $maximumCharacters)
                    ."\n[OCR EXTRACTION TRUNCATED: only the first {$maximumCharacters} characters were retained.]";
            }

            return $output;
        } catch (Throwable $exception) {
            Log::warning('Knowledge image OCR failed unexpectedly', [
                'source' => $source,
                'exception' => $exception::class,
            ]);

            return '';
        } finally {
            @unlink($imagePath);
        }
    }

    private function resolveOcrBinary(): ?string
    {
        if ($this->ocrBinaryResolved) {
            return $this->ocrBinary;
        }

        $this->ocrBinaryResolved = true;
        $configured = config('openai.knowledge_ocr_binary');
        $candidates = array_filter([
            is_string($configured) ? $configured : null,
            '/opt/homebrew/bin/tesseract',
            '/usr/local/bin/tesseract',
            '/usr/bin/tesseract',
        ]);

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $this->ocrBinary = $candidate;
            }
        }

        return null;
    }

    private function htmlToText(string $html): string
    {
        $html = preg_replace('~<!--.*?-->~s', ' ', $html) ?? '';
        $html = preg_replace('~<(script|style|iframe|object|embed|template|svg)\b[^>]*>.*?</\1>~is', ' ', $html) ?? '';
        $html = preg_replace('~<(br|/p|/div|/li|/h[1-6]|/tr|/blockquote)\b[^>]*>~i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\t ]+/', ' ', $text) ?? $text;

        return trim(preg_replace('/\R{3,}/u', "\n\n", $text) ?? $text);
    }

    public function htmlSourceForCode(string $html): string
    {
        $html = $this->sourceCodeForPiiScan($html);

        return Str::limit(trim($html), self::MAX_HTML_CODE_CONTEXT_CHARS, "\n<!-- Source truncated because it exceeds the safe chat limit. -->");
    }

    public function sourceCodeForEditing(string $source, int $maxCharacters = self::MAX_SOURCE_CODE_CONTEXT_CHARS): string
    {
        $source = $this->sourceCodeForPiiScan($source);
        if (! mb_check_encoding($source, 'UTF-8') || trim($source) === '') {
            return '';
        }

        return mb_substr($source, 0, $maxCharacters);
    }

    public function sourceCodeForPiiScan(string $source): string
    {
        if (! mb_check_encoding($source, 'UTF-8')) {
            return '';
        }

        return str_replace("\0", '', $source);
    }

    public function sourceCodeLanguage(string $extension): string
    {
        return match (strtolower($extension)) {
            'js', 'mjs', 'cjs' => 'javascript',
            'ts' => 'typescript',
            'py' => 'python',
            'rb' => 'ruby',
            'md' => 'markdown',
            'yml' => 'yaml',
            'sh' => 'bash',
            'h' => 'c',
            'hpp' => 'cpp',
            'cs' => 'csharp',
            default => strtolower($extension),
        };
    }

    /**
     * Extract only the requested PDF pages. This avoids handing the model
     * opening-page excerpts when the user asks about a later page.
     */
    public function extractPdfPagesText(string $binary, int $firstPage = 1, ?int $lastPage = null): string
    {
        $extractor = $this->pdfTextExtractor();
        if ($extractor === null) {
            Log::warning('Requested PDF pages cannot be extracted: pdftotext is unavailable');

            return '';
        }

        $dir = sys_get_temp_dir().'/chat_pdf_text_'.Str::random(24);
        if (! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            return '';
        }

        $input = $dir.'/source.pdf';

        try {
            if (file_put_contents($input, $binary) === false) {
                return '';
            }

            $maxPages = max(1, (int) config('openai.pdf_scan_max_pages', 10));
            $firstPage = max(1, $firstPage);
            $lastPage = min($lastPage ?? ($firstPage + $maxPages - 1), $firstPage + $maxPages - 1);
            $process = new Process([
                $extractor, '-layout', '-enc', 'UTF-8', '-f', (string) $firstPage,
                '-l', (string) $lastPage, $input, '-',
            ]);
            $process->setTimeout(45);
            $process->run();

            if (! $process->isSuccessful()) {
                Log::warning('Requested PDF page text extraction failed', [
                    'exit_code' => $process->getExitCode(),
                    'first_page' => $firstPage,
                    'last_page' => $lastPage,
                ]);

                return '';
            }

            return trim($process->getOutput());
        } catch (Throwable $e) {
            Log::warning('Requested PDF page text extraction failed', [
                'exception' => get_class($e),
                'first_page' => $firstPage,
                'last_page' => $lastPage,
            ]);

            return '';
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /**
     * Render scanned PDF pages as JPEG data URLs for the existing multimodal
     * chat flow. Text PDFs do not need this because their text is extracted
     * directly. Returns an empty array if Poppler is not installed/configured.
     *
     * @return array<int, string>
     */
    public function renderScannedPdfPages(string $binary, int $firstPage = 1, ?int $lastPage = null): array
    {
        $renderer = $this->pdfScanRenderer();
        if ($renderer === null) {
            Log::warning('Scanned PDF cannot be rendered: pdftoppm is unavailable');

            return [];
        }

        $dir = sys_get_temp_dir().'/chat_pdf_'.Str::random(24);
        if (! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            return [];
        }

        $input = $dir.'/source.pdf';
        $prefix = $dir.'/page';

        try {
            if (file_put_contents($input, $binary) === false) {
                return [];
            }

            $maxPages = max(1, (int) config('openai.pdf_scan_max_pages', 10));
            $firstPage = max(1, $firstPage);
            $lastPage = min($lastPage ?? ($firstPage + $maxPages - 1), $firstPage + $maxPages - 1);
            $process = new Process([
                $renderer, '-jpeg', '-f', (string) $firstPage, '-l', (string) $lastPage,
                '-scale-to-x', (string) max(320, config('openai.pdf_scan_max_width', 1280)), '-scale-to-y', '-1',
                $input, $prefix,
            ]);
            $process->setTimeout(45);
            $process->run();

            if (! $process->isSuccessful()) {
                Log::warning('Scanned PDF render failed', ['exit_code' => $process->getExitCode()]);

                return [];
            }

            $pages = glob($prefix.'-*.jpg') ?: [];
            natsort($pages);

            return collect($pages)
                ->take($maxPages)
                ->map(function (string $page): ?string {
                    $image = file_get_contents($page);

                    return $image !== false && strlen($image) <= 2 * 1024 * 1024
                        ? 'data:image/jpeg;base64,'.base64_encode($image)
                        : null;
                })
                ->filter()
                ->values()
                ->all();
        } catch (Throwable $e) {
            Log::warning('Scanned PDF render failed', ['exception' => get_class($e), 'message' => $e->getMessage()]);

            return [];
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function pdfScanRenderer(): ?string
    {
        $configured = config('openai.pdf_scan_renderer_binary');
        $candidates = array_filter([
            is_string($configured) ? $configured : null,
            '/opt/homebrew/bin/pdftoppm',
            '/usr/local/bin/pdftoppm',
            '/usr/bin/pdftoppm',
        ]);

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function pdfTextExtractor(): ?string
    {
        $configured = config('openai.pdf_text_extractor_binary');
        $candidates = array_filter([
            is_string($configured) ? $configured : null,
            '/opt/homebrew/bin/pdftotext',
            '/usr/local/bin/pdftotext',
            '/usr/bin/pdftotext',
        ]);

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Ap PII filter (Layer 1, regex) + cat do dai - dung cho text trich tu tai lieu
     * dinh kem trong chat truoc khi dua vao ngu canh gui cho model.
     */
    public function filterAndTruncate(string $text, int $maxChars = 20000): string
    {
        $text = $this->piiFilter->filter($text)['filtered'];

        return Str::limit($text, $maxChars);
    }

    private function readPdf(Filesystem $disk, string $path): string
    {
        $content = $disk->get($path);

        if (! $content) {
            return '';
        }

        try {
            $text = app(PdfTextExtractor::class)->extract($content);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::info('PDF text parser could not read Knowledge file; trying scan OCR', [
                'message' => $exception->getMessage(),
            ]);
            $text = '';
        }

        return $text !== '' ? $text : $this->extractScannedPdfText($content);
    }

    /**
     * Knowledge files cannot use the chat's vision request, so image-only PDFs
     * are OCR'd locally after ordinary PDF text extraction has failed.
     */
    private function extractScannedPdfText(string $binary): string
    {
        $parts = [];

        foreach ($this->renderScannedPdfPages($binary) as $index => $dataUrl) {
            $encoded = preg_replace('#^data:image/jpeg;base64,#', '', $dataUrl) ?? '';
            $image = base64_decode($encoded, true);
            if ($image === false) {
                continue;
            }

            $text = $this->ocrImage($image, 'jpg', 'scanned PDF page '.($index + 1));
            if ($text !== '') {
                $parts[] = '[Page '.($index + 1)."]\n".$text;
            }
        }

        return trim(implode("\n\n", $parts));
    }

    private function readWord(Filesystem $disk, string $path): string
    {
        $tmp = $this->tempCopy($disk, $path);

        if (! $tmp) {
            return '';
        }

        try {
            return $this->readWordFile($tmp, strtolower(pathinfo($path, PATHINFO_EXTENSION)));
        } finally {
            @unlink($tmp);
        }
    }

    private function readExcel(Filesystem $disk, string $path): string
    {
        $tmp = $this->tempCopy($disk, $path);

        if (! $tmp) {
            return '';
        }

        try {
            return $this->renderSpreadsheetText(SpreadsheetIOFactory::load($tmp));
        } finally {
            @unlink($tmp);
        }
    }

    private function readPresentation(Filesystem $disk, string $path): string
    {
        $tmp = $this->tempCopy($disk, $path);

        if (! $tmp) {
            return '';
        }

        try {
            return $this->readPresentationFile($tmp, strtolower(pathinfo($path, PATHINFO_EXTENSION)));
        } finally {
            @unlink($tmp);
        }
    }

    /** Read DOCX text directly so unsupported Word containers are not skipped. */
    private function readWordFile(string $path, string $extension): string
    {
        if ($extension === 'docx') {
            $text = $this->extractDocxPackageText($path);
            if ($text !== '') {
                return $this->decodeWordEntities($text);
            }
        }

        try {
            $text = trim($this->renderWordText(WordIOFactory::load($path)));

            if ($text !== '') {
                // Some Word exports store HTML entities as literal text.
                // Normalize these so "Goal &amp; Use Case" is read as one phrase.
                return $this->decodeWordEntities($text);
            }
        } catch (Throwable $exception) {
            Log::info('PhpWord could not parse document; checking remaining fallbacks', [
                'message' => $exception->getMessage(),
            ]);
        }

        if ($extension === 'doc') {
            return $this->extractLegacyWordText($path);
        }

        if ($extension !== 'docx') {
            return '';
        }

        return $this->extractEmbeddedOfficeImagesText($path, 'word/media/', 'Word document');
    }

    private function decodeWordEntities(string $text): string
    {
        // Word XML may encode an already-escaped HTML fragment, so one decode
        // pass can leave literal &amp; and &quot; in the extracted text.
        for ($pass = 0; $pass < 3; $pass++) {
            $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
        }

        return $text;
    }

    /**
     * macOS includes textutil, which provides a safe best-effort reader for
     * legacy binary .doc files that PhpWord cannot open. Other environments
     * simply return an empty result and retain the normal user-facing notice.
     */
    private function extractLegacyWordText(string $path): string
    {
        $textutil = '/usr/bin/textutil';
        if (! is_executable($textutil)) {
            return '';
        }

        try {
            $process = new Process([$textutil, '-convert', 'txt', '-stdout', $path]);
            $process->setTimeout(20);
            $process->run();

            return $process->isSuccessful() ? trim($process->getOutput()) : '';
        } catch (Throwable $exception) {
            Log::info('Legacy Word fallback could not read document', [
                'message' => $exception->getMessage(),
            ]);

            return '';
        }
    }

    /**
     * Read the textual XML directly rather than loading it as a strict DOM.
     * This is intentionally a recovery path for imperfect, but user-readable,
     * DOCX files. It never executes document content.
     */
    private function extractDocxPackageText(string $path): string
    {
        $archive = new ZipArchive;

        if ($archive->open($path) !== true) {
            return '';
        }

        try {
            $parts = [];

            for ($index = 0; $index < $archive->numFiles; $index++) {
                $name = $archive->getNameIndex($index);

                if (! is_string($name) || ! preg_match('~^word/(?:document|header[0-9]+|footer[0-9]+)\\.xml$~', $name)) {
                    continue;
                }

                $xml = $archive->getFromIndex($index);

                if (! is_string($xml) || $xml === '') {
                    continue;
                }

                $text = $this->extractTextFromWordXml($xml);

                if ($text !== '') {
                    $parts[] = $text;
                }
            }

            return trim(implode("\n", $parts));
        } finally {
            $archive->close();
        }
    }

    /**
     * PPTX files are ZIP packages. Reading their text nodes directly avoids
     * adding a large PowerPoint dependency solely for extraction.
     */
    private function readPresentationFile(string $path, string $extension): string
    {
        if ($extension !== 'pptx') {
            return '';
        }

        $archive = new ZipArchive;
        if ($archive->open($path) !== true) {
            return '';
        }

        try {
            $slides = [];

            for ($index = 0; $index < $archive->numFiles; $index++) {
                $name = $archive->getNameIndex($index);
                if (! is_string($name) || preg_match('~^ppt/slides/slide(\\d+)\\.xml$~', $name, $match) !== 1) {
                    continue;
                }

                $xml = $archive->getFromIndex($index);
                if (! is_string($xml)) {
                    continue;
                }

                preg_match_all('~<a:t\\b[^>]*>(.*?)</a:t>~si', $xml, $textMatches);
                $text = html_entity_decode(implode('', $textMatches[1] ?? []), ENT_QUOTES | ENT_XML1, 'UTF-8');
                $text = trim(preg_replace('/[\\t ]+/u', ' ', $text) ?? $text);

                if ($text !== '') {
                    $slides[(int) $match[1]] = '[Slide '.(int) $match[1]."]\n".$text;
                }
            }

            ksort($slides);
            $text = trim(implode("\n\n", $slides));

            return $text !== '' ? $text : $this->extractEmbeddedOfficeImagesText($path, 'ppt/media/', 'PowerPoint presentation');
        } finally {
            $archive->close();
        }
    }

    /**
     * If a modern Office document has no selectable text, it is commonly a
     * scan stored as images. OCR a bounded number of embedded images locally.
     */
    private function extractEmbeddedOfficeImagesText(string $path, string $mediaPrefix, string $source): string
    {
        $archive = new ZipArchive;
        if ($archive->open($path) !== true) {
            return '';
        }

        try {
            $parts = [];
            $processed = 0;

            for ($index = 0; $index < $archive->numFiles && $processed < self::MAX_EMBEDDED_OFFICE_IMAGES_FOR_OCR; $index++) {
                $name = $archive->getNameIndex($index);
                if (! is_string($name) || ! str_starts_with($name, $mediaPrefix)) {
                    continue;
                }

                $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (! in_array($extension, self::OCR_IMAGE_EXTENSIONS, true)) {
                    continue;
                }

                $image = $archive->getFromIndex($index);
                if (! is_string($image) || $image === '') {
                    continue;
                }

                $processed++;
                $text = $this->ocrImage($image, $extension, $source.' embedded image');
                if ($text !== '') {
                    $parts[] = $text;
                }
            }

            return $parts === []
                ? ''
                : "[Text read from scanned images in {$source}]\n".implode("\n\n", $parts);
        } finally {
            $archive->close();
        }
    }

    private function extractTextFromWordXml(string $xml): string
    {
        // Read text in document order, including text boxes and tables. XML
        // separators (paragraphs, breaks, tabs and hyphens) are not stop signs.
        preg_match_all(
            '~<w:(p|br|cr|tab|noBreakHyphen|softHyphen)\b[^>]*\/?>|</w:p>|<((?:w|m):(?:t|instrText))\b[^>]*>(.*?)</\2>~si',
            $xml,
            $matches,
            PREG_SET_ORDER,
        );

        $text = '';
        foreach ($matches as $match) {
            if (($match[2] ?? '') !== '') {
                $text .= $match[3] ?? '';
            } elseif (in_array(strtolower($match[1] ?? ''), ['nobreakhyphen', 'softhyphen'], true)) {
                $text .= '-';
            } elseif (($match[1] ?? '') === 'tab') {
                $text .= ' ';
            } else {
                $text .= "\n";
            }
        }

        if ($text === '') {
            $text = strip_tags($xml);
        }

        $text = $this->decodeWordEntities($text);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[\\t ]+/u', ' ', $text) ?? $text;

        return trim(preg_replace('/\n{3,}/', "\n\n", $text) ?? $text);
    }

    /**
     * @param  Spreadsheet  $spreadsheet
     */
    private function renderSpreadsheetText($spreadsheet): string
    {
        $text = '';

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $text .= "[Sheet: {$sheet->getTitle()}]\n";

            foreach ($sheet->toArray() as $row) {
                $cells = array_map(fn ($cell): string => $cell === null ? '' : trim((string) $cell), $row);
                if (array_filter($cells, fn (string $cell): bool => $cell !== '') !== []) {
                    $text .= implode(' | ', $cells)."\n";
                }
            }

            $text .= "\n";
        }

        return trim($text);
    }

    private function tempCopy(Filesystem $disk, string $path): ?string
    {
        $content = $disk->get($path);

        if (! $content) {
            return null;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'knowledge_');

        if ($tmp === false) {
            return null;
        }

        file_put_contents($tmp, $content);

        return $tmp;
    }

    private function renderWordText(PhpWord $phpWord): string
    {
        $text = '';

        foreach ($phpWord->getSections() as $section) {
            $this->appendElementText($text, $section->getElements());
        }

        return $text;
    }

    /**
     * @param  array<int, object>  $elements
     */
    private function appendElementText(string &$text, array $elements): void
    {
        foreach ($elements as $element) {
            if ($element instanceof TextRun) {
                $this->appendElementText($text, $element->getElements());

                continue;
            }

            if (method_exists($element, 'getText')) {
                try {
                    $value = $element->getText();
                    if (is_string($value) && $value !== '') {
                        $text .= $value."\n";
                    }
                } catch (Throwable) {
                    // Bỏ qua element không lấy được text.
                }
            }

            if ($element instanceof Table) {
                foreach ($element->getRows() as $row) {
                    foreach ($row->getCells() as $cell) {
                        $this->appendElementText($text, $cell->getElements());
                    }
                }
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function validationRules(): array
    {
        return [
            'knowledge' => 'nullable|array',
            'knowledge.*' => [
                'file',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value instanceof UploadedFile && self::isSupportedKnowledgeUpload($value)) {
                        return;
                    }

                    $fail('Chỉ chấp nhận file: '.implode(', ', self::ALLOWED_EXTENSIONS));
                },
            ],
        ];
    }

    private static function isSupportedKnowledgeUpload(UploadedFile $file): bool
    {
        if (! $file->isValid()) {
            return false;
        }

        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return false;
        }

        if ($extension === 'md') {
            if (! in_array($file->getMimeType(), ['text/plain', 'text/markdown', 'text/x-markdown', 'text/html'], true)) {
                return false;
            }

            $content = $file->get();

            return is_string($content) && mb_check_encoding($content, 'UTF-8') && ! str_contains($content, "\0");
        }

        if (in_array($file->guessExtension(), self::ALLOWED_EXTENSIONS, true)) {
            return true;
        }

        return self::isOpenXmlArchive($file, $extension);
    }

    private static function isOpenXmlArchive(UploadedFile $file, string $extension): bool
    {
        if (! class_exists(ZipArchive::class)) {
            return false;
        }

        $package = match ($extension) {
            'docx' => ['word/document.xml', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml'],
            'xlsx' => ['xl/workbook.xml', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml'],
            'pptx' => ['ppt/presentation.xml', 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml'],
            default => null,
        };

        if ($package === null) {
            return false;
        }

        [$mainPart, $mainContentType] = $package;

        $archive = new ZipArchive;
        if ($archive->open($file->getPathname()) !== true) {
            return false;
        }

        try {
            if ($archive->locateName($mainPart) === false) {
                return false;
            }

            $contentTypes = $archive->getFromName('[Content_Types].xml');

            return is_string($contentTypes) && str_contains($contentTypes, $mainContentType);
        } finally {
            $archive->close();
        }
    }
}
