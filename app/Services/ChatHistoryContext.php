<?php

namespace App\Services;

class ChatHistoryContext
{
    /** @param array<int, array<string, mixed>> $tools */
    public function historyBudget(string $model, string $systemPrompt, array $tools, bool $usesSpecialists): int
    {
        $window = (int) config('openai.context_window_tokens.'.$model, 1_050_000);
        $output = max((int) config('openai.max_tokens'), (int) config('openai.long_max_tokens'));
        $reserved = 512 + 2 * $output + strlen($systemPrompt) + strlen(json_encode($tools, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        if ($usesSpecialists) {
            $reserved += (int) config('agent_connections.max_turn_tokens', 32000);
        }

        return max(0, $window - $reserved);
    }

    /**
     * @param  array{role: string, content: string|array<int, array<string, mixed>>}  $current
     * @param  iterable<int, array{role: string, content: string}>  $previous  Newest first, keyed by message ID
     * @param  array<int, array{role: string, content: string}>  $priority
     * @return array{messages: list<array{role: string, content: string|array<int, array<string, mixed>>}>, omitted: bool, section: ?array{id: int, offset: int, next: ?int}}
     */
    public function select(array $current, iterable $previous, array $priority, int $budget, ?int $focusId = null, int $offset = 0, ?string $focusText = null): array
    {
        $remaining = $budget - $this->estimate($current['content']);
        $selected = [];
        $omitted = false;
        $section = null;
        foreach ($priority as $id => $message) {
            $cost = $this->estimate($message['content']);
            if ($id === $focusId && ($offset > 0 || $cost > $remaining) && $remaining >= 128) {
                $source = $focusText ?? $message['content'];
                $slice = mb_strcut($source, $offset, $remaining - 24, 'UTF-8');
                $end = $offset + strlen($slice);
                if ($end < strlen($source)) {
                    $lineBreak = strrpos($slice, "\n");
                    if ($lineBreak !== false && $lineBreak >= strlen($slice) * 0.8) {
                        $slice = substr($slice, 0, $lineBreak + 1);
                        $end = $offset + strlen($slice);
                    }
                }

                if ($offset > 0 || $end < strlen($source)) {
                    $section = ['id' => $id, 'offset' => $offset, 'next' => $end < strlen($source) ? $end : null];
                } else {
                    $omitted = true;
                }
                $message['content'] = $slice;
                $cost = $this->estimate($slice);
            }
            if ($cost > $remaining) {
                $omitted = true;

                continue;
            }
            $selected[$id] = $message;
            $remaining -= $cost;
        }

        foreach ($previous as $id => $message) {
            if (isset($priority[$id])) {
                continue;
            }
            $cost = $this->estimate($message['content']);
            if ($cost > $remaining) {
                $omitted = true;

                break;
            }
            $selected[$id] = $message;
            $remaining -= $cost;
        }

        ksort($selected);

        return ['messages' => [...array_values($selected), $current], 'omitted' => $omitted, 'section' => $section];
    }

    /** @param string|array<int, array<string, mixed>> $content */
    private function estimate(string|array $content): int
    {
        // Allow up to one token per UTF-8 byte plus message framing. Images
        // have a separate allowance because their Base64 bytes are not input text.
        if (is_string($content)) {
            return strlen($content) + 24;
        }

        $tokens = 24;
        foreach ($content as $part) {
            $tokens += ($part['type'] ?? '') === 'image_url' ? 10000 : strlen((string) ($part['text'] ?? '')) + 24;
        }

        return $tokens;
    }
}
