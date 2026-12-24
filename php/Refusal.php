<?php

declare(strict_types=1);

namespace Backups;

use Illuminate\Http\JsonResponse;
use Node\Trouble;
use RuntimeException;
use Throwable;

/** Something cannot be done, with a short code and a sentence for people. */
final class Refusal extends RuntimeException
{
    /** @param array<string, string|int> $values */
    public function __construct(public readonly string $reason, public readonly array $values = [], private readonly int $status = 422)
    {
        parent::__construct(self::words($reason, $values));
    }

    /** The sentence for a code, ours or one of the program on the node, in the language of the reader. @param array<string, string|int> $values */
    public static function words(string $code, array $values = []): string
    {
        return Language::ofReader(function () use ($code, $values): string {
            $key = "ext-backups-plus::trouble.$code";
            $words = trans($key, $values);

            // Some sentences of the program end with a technical detail, which is not known here.
            return is_string($words) && $words !== $key ? $words : (string) preg_replace('/\s*[:：]\s*$/u', '.', (new Trouble($code))->getMessage());
        });
    }

    /** @return array{string, string} code and technical detail of anything that went wrong */
    public static function codeOf(Throwable $trouble): array
    {
        return match (true) {
            $trouble instanceof self => [$trouble->reason, ''],
            // The program calls this a trouble of the storage, but there is just nothing to store.
            $trouble instanceof Trouble && str_contains($trouble->detail, 'snapshot is empty') => ['no_files', ''],
            $trouble instanceof Trouble && $trouble->reason === 'store' && preg_match('/no space left|disk quota|quota exceeded/i', $trouble->detail) === 1 => ['store_full', mb_substr($trouble->detail, 0, 300)],
            $trouble instanceof Trouble => [mb_substr($trouble->reason, 0, 40), mb_substr($trouble->detail, 0, 300)],
            default => ['unknown', ''],
        };
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage(), 'code' => $this->reason], $this->status);
    }

    /** Said to the person who asked. For the panel it is no fault of the extension, so its log and its list of extensions stay clean. */
    public function report(): bool
    {
        return true;
    }
}
