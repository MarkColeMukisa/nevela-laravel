<?php

namespace Nevela\Laravel\Assistant;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Nevela\Laravel\Support\SchemaFacts;

/**
 * The assistant's knowledge base: what it should know that isn't in the app's records
 * (a refund policy, a handbook, how the team words things). Staff add documents on the
 * dashboard's AI → Knowledge page; the assistant finds passages in them with search_knowledge.
 *
 * Search is by keyword: passages are scored by how many of the asked words they hold, then how
 * often. It is not semantic search, and the tool says so, so the model asks in the document's
 * own words rather than a paraphrase that would find nothing.
 */
final class Knowledge
{
    public const DOCUMENTS = 'nevela_knowledge_documents';

    public const PASSAGES = 'nevela_knowledge_passages';

    /** The most text one document may hold. Longer is refused, not cut: a cut handbook makes an assistant sure of the wrong ending. */
    public const MAX_CHARACTERS = 400000;

    /** A passage: a few paragraphs, so several fit beside the question. The overlap keeps a sentence across a boundary findable from both sides. */
    private const PASSAGE = 1200;

    private const OVERLAP = 150;

    /** Words in nearly every passage and question: they would match everything and rank nothing. */
    private const COMMON = ['the', 'and', 'for', 'are', 'was', 'were', 'what', 'does', 'did', 'how', 'who', 'why', 'when', 'where', 'which', 'with', 'this', 'that', 'these', 'those', 'have', 'has', 'had', 'can', 'could', 'should', 'would', 'will', 'you', 'your', 'our', 'about', 'from', 'into', 'there', 'their', 'they', 'them', 'its', 'not', 'any', 'all', 'but', 'tell', 'please', 'say', 'says'];

    public static function ready(): bool
    {
        return Assistant::ready() && SchemaFacts::hasTable(self::DOCUMENTS) && SchemaFacts::hasTable(self::PASSAGES);
    }

    /** Whether there is anything to search: the tool is only offered when there is. */
    public static function any(): bool
    {
        return self::ready() && DB::table(self::DOCUMENTS)->exists();
    }

    /** @return list<array{id: int, title: string, source: ?string, characters: int, createdAt: ?string}> */
    public static function documents(): array
    {
        return DB::table(self::DOCUMENTS)
            ->orderByDesc('id')
            ->get(['id', 'title', 'source', 'characters', 'created_at'])
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'title' => (string) $row->title,
                'source' => $row->source,
                'characters' => (int) $row->characters,
                'createdAt' => $row->created_at === null ? null : Carbon::parse((string) $row->created_at)->toJSON(),
            ])
            ->all();
    }

    /** Keeps a document and its passages, together or not at all. */
    public static function add(string $title, string $text, ?string $source = null): int
    {
        $text = self::clean($text);

        return DB::transaction(function () use ($title, $text, $source) {
            $now = now();
            $id = (int) DB::table(self::DOCUMENTS)->insertGetId([
                'title' => trim($title),
                'source' => $source === null || trim($source) === '' ? null : trim($source),
                'text' => $text,
                'characters' => mb_strlen($text),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $rows = [];
            foreach (self::split($text) as $position => $passage) {
                $rows[] = ['document_id' => $id, 'position' => $position, 'text' => $passage];
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table(self::PASSAGES)->insert($chunk);
            }

            return $id;
        });
    }

    public static function remove(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            DB::table(self::PASSAGES)->where('document_id', $id)->delete();

            return DB::table(self::DOCUMENTS)->where('id', $id)->delete() > 0;
        });
    }

    /**
     * The passages that best match a question, best first.
     *
     * The database narrows to passages holding any of the words; the scoring is done here, as
     * "how many of the words, how often" is plain PHP and dialect-specific SQL.
     *
     * @return list<array{document: string, documentId: int, position: int, text: string}>
     */
    public static function search(string $question, int $limit = 6): array
    {
        $words = self::words($question);
        if ($words === []) {
            return [];
        }
        $limit = max(1, min(20, $limit));
        $candidates = DB::table(self::PASSAGES.' as p')
            ->join(self::DOCUMENTS.' as d', 'd.id', '=', 'p.document_id')
            ->where(function ($query) use ($words) {
                foreach ($words as $word) {
                    $query->orWhereRaw('LOWER(p.text) LIKE ?', ['%'.$word.'%']);
                }
            })
            ->limit(300)
            ->get(['p.document_id', 'p.position', 'p.text', 'd.title']);

        $hits = [];
        foreach ($candidates as $row) {
            $lower = mb_strtolower((string) $row->text);
            $matched = 0;
            $score = 0;
            foreach ($words as $word) {
                $count = substr_count($lower, $word);
                if ($count > 0) {
                    $matched++;
                    $score += $count;
                }
            }
            if ($matched === 0) {
                continue;
            }
            // All the words beats one word many times, which a bare count would reward.
            $hits[] = ['score' => $score + $matched * 10, 'document' => (string) $row->title, 'documentId' => (int) $row->document_id, 'position' => (int) $row->position, 'text' => (string) $row->text];
        }
        usort($hits, fn ($a, $b) => [$b['score'], $a['documentId'], $a['position']] <=> [$a['score'], $b['documentId'], $b['position']]);

        return array_map(fn ($hit) => array_diff_key($hit, ['score' => true]), array_slice($hits, 0, $limit));
    }

    /**
     * The words of a question worth searching for: lowercased, three letters or more and not
     * among COMMON ("the" matches everything and ranks nothing), at most twelve. No stemming: one wrong in twenty
     * is worse than none when the word is a product's name.
     *
     * @return list<string>
     */
    public static function words(string $question): array
    {
        $fields = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($question), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = [];
        foreach ($fields as $field) {
            if (mb_strlen($field) >= 3 && ! in_array($field, self::COMMON, true) && ! in_array($field, $words, true)) {
                $words[] = $field;
            }
            if (count($words) === 12) {
                break;
            }
        }

        return $words;
    }

    /**
     * A document in passages of about PASSAGE characters, each ending at a paragraph, a
     * sentence or a space when there is one near, overlapping the next by OVERLAP.
     *
     * @return list<string>
     */
    public static function split(string $text): array
    {
        $text = self::clean($text);
        $length = mb_strlen($text);
        if ($length === 0) {
            return [];
        }
        $passages = [];
        $start = 0;
        while ($start < $length) {
            $end = min($length, $start + self::PASSAGE);
            if ($end < $length) {
                $window = mb_substr($text, $start, $end - $start);
                foreach (["\n\n", '. ', "\n", ' '] as $break) {
                    $at = mb_strrpos($window, $break);
                    if ($at !== false && $at > self::PASSAGE / 2) {
                        $end = $start + $at + mb_strlen($break);
                        break;
                    }
                }
            }
            $passage = trim(mb_substr($text, $start, $end - $start));
            if ($passage !== '') {
                $passages[] = $passage;
            }
            if ($end >= $length) {
                break;
            }
            $start = max($start + 1, $end - self::OVERLAP);
        }

        return $passages;
    }

    private static function clean(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }
}
