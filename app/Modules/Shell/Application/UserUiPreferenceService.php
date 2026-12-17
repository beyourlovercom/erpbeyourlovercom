<?php
namespace App\Modules\Shell\Application;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Shell\Infrastructure\Models\UserUiPreference;
use Illuminate\Support\Facades\DB;
final class UserUiPreferenceService
{
    public function get(User $user, string $namespace): ?array
    {
        return UserUiPreference::query()->where('user_id', $user->id)->where('namespace', $namespace)->value('value');
    }
    public function put(User $user, string $namespace, array $value): array
    {
        $preference = UserUiPreference::query()->updateOrCreate(
            ['user_id' => $user->id, 'namespace' => $namespace],
            ['value' => $value],
        );
        return $preference->value ?? [];
    }
    /** Stable compare-and-swap token, independent of JSON object key order. */
    public function revision(User $user, string $namespace, ?array $value): string
    {
        $normalize = function (mixed $input) use (&$normalize): mixed {
            if (! is_array($input)) return $input;
            if (! array_is_list($input)) ksort($input);
            return array_map($normalize, $input);
        };
        return hash('sha256', json_encode([$user->getKey(), $namespace, $normalize($value)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Serialize even the first write (when the preference row does not yet exist). */
    public function putGrid(User $user, string $namespace, array $value, ?string $baseRevision): array
    {
        return DB::transaction(function () use ($user, $namespace, $value, $baseRevision): array {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $current = $this->get($user, $namespace);
            $revision = $this->revision($user, $namespace, $current);
            // Old open browser tabs may not overwrite a migrated fixed-ID layout.
            $protected = isset($current['fixedLeftIds'], $current['fixedRightIds']);
            $incoming = isset($value['fixedLeftIds'], $value['fixedRightIds']);
            $omsLayout = isset($current['pinnedLeft'], $current['pinnedRight'])
                || isset($value['pinnedLeft'], $value['pinnedRight']) || $incoming;
            if (($omsLayout && $baseRevision === null) || ($baseRevision !== null && ! hash_equals($revision, $baseRevision))
                || ($protected && (! $incoming || $baseRevision === null))) {
                return ['conflict'=>true, 'value'=>$current, 'revision'=>$revision];
            }
            // A current-revision write from an older client may update the layout,
            // but cannot erase action settings it does not understand.
            if (array_key_exists('actionChoices', $current ?? []) && ! array_key_exists('actionChoices', $value)) {
                $value['actionChoices'] = $current['actionChoices'];
            }
            $saved = $this->put($user, $namespace, $value);
            return ['conflict'=>false, 'value'=>$saved, 'revision'=>$this->revision($user, $namespace, $saved)];
        }, 3);
    }
}
