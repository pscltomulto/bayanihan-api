<?php

namespace App\Queries;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

/**
 * The one cursor scheme of the task and application lists (decision 0004, fix
 * round 1; decision 0005, fix round 1): a keyset on the sort values (the
 * feed's standing band, distance or created_at, then ulid), encrypted with the
 * app key together with the list and, for the viewer's own lists, the viewer.
 * The feed's keys include the poster's standing band, which is not public, so
 * the payload is encrypted rather than only signed. Feed cursors are positions
 * any viewer may use. Anything else is a 422.
 *
 * Format: base64url (no padding) of Crypt::encryptString(JSON {"s": scope,
 * "v": viewer, "k": [...]}), so it needs no escaping in a query string.
 */
final class PageCursor
{
    /**
     * @param  list<string>  $keys
     */
    public static function encode(string $scope, ?int $viewerId, array $keys): string
    {
        return rtrim(strtr(Crypt::encryptString((string) json_encode(['s' => $scope, 'v' => $viewerId, 'k' => $keys])), '+/', '-_'), '=');
    }

    /**
     * @return list<string> the $count keys of a cursor issued for this scope and viewer
     *
     * @throws ValidationException on cursor
     */
    public static function decode(string $cursor, string $scope, ?int $viewerId, int $count): array
    {
        $decoded = null;

        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $cursor) === 1) {
            $standard = strtr($cursor, '-_', '+/');

            try {
                $decoded = json_decode(Crypt::decryptString($standard.str_repeat('=', (4 - strlen($standard) % 4) % 4)), true);
            } catch (DecryptException) {
            }
        }

        $keys = is_array($decoded) && ($decoded['s'] ?? null) === $scope && ($decoded['v'] ?? null) === $viewerId ? ($decoded['k'] ?? null) : null;

        if (is_array($keys) && array_is_list($keys) && count($keys) === $count && count(array_filter($keys, 'is_string')) === $count) {
            return $keys;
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
}
