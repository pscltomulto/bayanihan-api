<?php

namespace App\Queries;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * The one cursor scheme of the task lists (decision 0004, fix round 1): a
 * keyset on public values only (the feed's standing band, distance or
 * created_at, then ulid), signed with the app key for one list (and, for the
 * viewer's own lists, one viewer; feed cursors are public positions any viewer
 * may use). Anything else is a 422.
 *
 * Format: base64url(JSON {"k": [...]}) "." base64url(HMAC-SHA256, 16 bytes).
 */
final class PageCursor
{
    /**
     * Derived keys by APP_KEY, so the HKDF runs once per process and key.
     *
     * @var array<string, string>
     */
    private static array $keys = [];

    /**
     * @param  list<string>  $keys
     */
    public static function encode(string $scope, ?int $viewerId, array $keys): string
    {
        $payload = self::base64((string) json_encode(['k' => $keys]));

        return $payload.'.'.self::sign($scope, $viewerId, $payload);
    }

    /**
     * @return list<string> the $count keys of a cursor issued for this scope and viewer
     *
     * @throws ValidationException on cursor
     */
    public static function decode(string $cursor, string $scope, ?int $viewerId, int $count): array
    {
        $parts = explode('.', $cursor);

        if (count($parts) === 2 && hash_equals(self::sign($scope, $viewerId, $parts[0]), $parts[1])) {
            $decoded = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
            $keys = is_array($decoded) ? ($decoded['k'] ?? null) : null;

            if (is_array($keys) && array_is_list($keys) && count($keys) === $count && count(array_filter($keys, 'is_string')) === $count) {
                return $keys;
            }
        }

        throw ValidationException::withMessages(['cursor' => 'The cursor is not valid for this list.']);
    }

    /**
     * Run $query (already filtered and ordered past the cursor) for one page and
     * build the next cursor from the last row with $keysOf.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  Closure(TModel): list<string>  $keysOf
     * @return array{0: Collection<int, TModel>, 1: string|null}
     */
    public static function page(Builder $query, int $perPage, string $scope, ?int $viewerId, Closure $keysOf): array
    {
        $rows = $query->limit($perPage + 1)->get();

        if ($rows->count() <= $perPage) {
            return [$rows, null];
        }

        $rows = $rows->take($perPage)->values();
        /** @var TModel $last */
        $last = $rows->last();

        return [$rows, self::encode($scope, $viewerId, $keysOf($last))];
    }

    /**
     * Newest first on (created_at, ulid) of the query's table, both descending, after the cursor.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array{0: Collection<int, TModel>, 1: string|null}
     */
    public static function newestPage(Builder $query, int $perPage, ?string $cursor, string $scope, ?int $viewerId): array
    {
        $table = $query->getModel()->getTable();
        $query->orderByDesc("{$table}.created_at")->orderByDesc("{$table}.ulid");

        if ($cursor !== null) {
            [$createdAt, $ulid] = self::decode($cursor, $scope, $viewerId, 2);
            $query->where(fn (Builder $q) => $q->where("{$table}.created_at", '<', $createdAt)
                ->orWhere(fn (Builder $q) => $q->where("{$table}.created_at", $createdAt)->where("{$table}.ulid", '<', $ulid)));
        }

        return self::page($query, $perPage, $scope, $viewerId, fn (Model $row) => [(string) $row->getRawOriginal('created_at'), (string) $row->getAttribute('ulid')]);
    }

    private static function sign(string $scope, ?int $viewerId, string $payload): string
    {
        $mac = hash_hmac('sha256', "{$scope}|{$viewerId}|{$payload}", self::key(), true);

        return self::base64(substr($mac, 0, 16));
    }

    /**
     * A key of its own, derived from APP_KEY, so a cursor MAC is never a MAC
     * under the key that also encrypts cookies and sessions.
     */
    private static function key(): string
    {
        $appKey = (string) config('app.key');

        return self::$keys[$appKey] ??= hash_hkdf('sha256', str_starts_with($appKey, 'base64:') ? (string) base64_decode(substr($appKey, 7), true) : $appKey, 32, 'bayanihan task cursor v1');
    }

    private static function base64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
