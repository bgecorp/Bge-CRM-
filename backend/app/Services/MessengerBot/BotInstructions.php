<?php

namespace App\Services\MessengerBot;

use App\Models\BotInstructionVersion;

/** Reads and saves the Messenger bot's instructions, keeping every saved version. */
class BotInstructions
{
    /** Section keys in the order Claude reads them. */
    public static function keys(): array
    {
        return array_keys(config('messenger_bot.sections'));
    }

    /** Validation rules for a full set of instructions. */
    public static function rules(): array
    {
        $rules = [];
        foreach (self::keys() as $key) {
            $max = $key === 'detailed' ? config('messenger_bot.detailed_max_chars') : config('messenger_bot.section_max_chars');
            $rules[$key] = ['present', 'nullable', 'string', 'max:'.$max];
        }

        return $rules;
    }

    /** Keeps only known sections, as trimmed strings (missing ones become empty). */
    public static function normalize(array $content): array
    {
        $clean = [];
        foreach (self::keys() as $key) {
            $clean[$key] = trim((string) ($content[$key] ?? ''));
        }

        return $clean;
    }

    public function latest(): ?BotInstructionVersion
    {
        return BotInstructionVersion::latest('id')->first();
    }

    /** The instructions in use: the newest saved version, or the first draft if none was saved. */
    public function current(): array
    {
        return self::normalize($this->latest()?->content ?? config('messenger_bot.draft'));
    }

    /**
     * The owner's rule: the instructions never name the company, only LongLife. Rewrites the
     * instructions in use and saves them as a new version (earlier versions stay in the history,
     * so the old wording can be read or restored). Returns true when something was changed.
     */
    /**
     * Replaces one saved section with new text, as a new version, but only if the saved section
     * still reads as $old (spacing aside). A section somebody rewrote is left alone.
     */
    public function replaceUnchangedSection(string $section, string $old, string $new): bool
    {
        $latest = $this->latest();
        if (! $latest) {
            return false;
        }
        $content = self::normalize($latest->content);
        $squash = fn (string $text) => trim(preg_replace('/\s+/u', ' ', $text));
        if ($squash($content[$section] ?? '') !== $squash($old)) {
            return false;
        }
        $content[$section] = $new;
        BotInstructionVersion::create(['content' => $content, 'saved_by' => null, 'restored_from' => null]);

        return true;
    }

    public function removeCompanyName(): bool
    {
        $latest = $this->latest();
        if (! $latest) {
            return false;
        }
        $before = self::normalize($latest->content);
        $after = array_map(fn (string $text) => Conversations::withoutCompanyName($text), $before);
        if ($after === $before) {
            return false;
        }
        BotInstructionVersion::create(['content' => $after, 'saved_by' => null, 'restored_from' => null]);

        return true;
    }

    /** Saves a new version unless nothing changed. Returns the version in use. */
    public function save(array $content, ?int $userId, ?int $restoredFrom = null): BotInstructionVersion
    {
        $content = self::normalize($content);
        $latest = $this->latest();
        if ($latest && self::normalize($latest->content) === $content) {
            return $latest;
        }

        return BotInstructionVersion::create(['content' => $content, 'saved_by' => $userId, 'restored_from' => $restoredFrom]);
    }

    public function restore(BotInstructionVersion $version, ?int $userId): BotInstructionVersion
    {
        return $this->save($version->content, $userId, $version->id);
    }

    /** Newest first, with who saved each one. */
    public function history(int $limit = 30): array
    {
        return BotInstructionVersion::with('savedBy:id,name')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (BotInstructionVersion $v) => [
                'id' => $v->id,
                'saved_at' => $v->created_at?->toIso8601String(),
                'saved_by' => $v->savedBy?->name,
                'restored_from' => $v->restored_from,
                'characters' => array_sum(array_map('mb_strlen', self::normalize($v->content))),
            ])
            ->all();
    }
}
