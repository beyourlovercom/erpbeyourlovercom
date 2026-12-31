<?php
namespace App\Modules\Shell\Experience\Controllers;
use App\Modules\Shell\Application\UserUiPreferenceService;
use App\Modules\Shell\Application\WorkspacePreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
final class UserUiPreferenceController
{
    // JavaScript exact integer precision is the representation bound, not a
    // user/business column-width maximum. Accept historical zero widths in the
    // compact format; the new Grid normalizes them to its actual 10px minimum.
    private const MAX_SAFE_GRID_WIDTH = 9_007_199_254_740_991;
    public function __construct(private readonly UserUiPreferenceService $preferences) {}
    public function show(Request $request, string $namespace): JsonResponse
    {
        abort_if(str_starts_with(strtolower($namespace), 'mail.signature.') || str_starts_with(strtolower($namespace), 'mail.contacts.'),403);
        $value = $this->preferences->get($request->user(), $namespace);
        if ($namespace === WorkspacePreference::NAMESPACE && $value !== null) {
            $value = app(WorkspacePreference::class)->normalize($request->user(), $value);
        }
        return response()->json(['namespace' => $namespace, 'value' => $value]
            + ($namespace === WorkspacePreference::NAMESPACE ? ['userId'=>$request->user()->id] : [])
            + (str_starts_with($namespace, 'grid.') ? ['revision'=>$this->preferences->revision($request->user(), $namespace, $value)] : []));
    }
    // Large registry layouts contain stable column IDs and primitive presentation
    // values only. Keep the historical 64 KiB limit for arbitrary preferences.
    private function isBoundedCompactGridLayout(string $namespace, mixed $value): bool
    {
        if (! str_starts_with($namespace, 'grid.') || ! is_array($value) || ($value['version'] ?? null) !== 1) return false;
        if (array_diff(array_keys($value), ['version','compactColumns','pinnedLeft','pinnedRight','fixedLeftIds','fixedRightIds','defaultHiddenIds','actionChoices','density','pageSize'])) return false;
        $columns = $value['compactColumns'] ?? null;
        if (! is_array($columns) || ! array_is_list($columns) || count($columns) < 400 || count($columns) > 4096) return false;
        foreach ($columns as $column) {
            if (! is_array($column) || ! array_is_list($column) || count($column) !== 4) return false;
            [$id,$hide,$width,$sort] = $column;
            if (! is_string($id) || strlen($id) > 200 || ! preg_match('/^[A-Za-z0-9_.:-]+$/D',$id)) return false;
            if (! in_array($hide,[0,1],true)) return false;
            if ($width !== null && (! is_int($width) || $width < 0 || $width > self::MAX_SAFE_GRID_WIDTH)) return false;
            if (! in_array($sort,[null,'asc','desc'],true)) return false;
        }
        foreach (['pinnedLeft','pinnedRight'] as $key) {
            if (isset($value[$key]) && (! is_int($value[$key]) || $value[$key] < 0 || $value[$key] > 4096)) return false;
        }
        $fixed = [];
        foreach (['fixedLeftIds','fixedRightIds'] as $key) {
            if (! array_key_exists($key, $value)) continue;
            if (! is_array($value[$key]) || ! array_is_list($value[$key]) || count($value[$key]) > 4096) return false;
            foreach ($value[$key] as $id) {
                if (! is_string($id) || strlen($id) > 200 || ! preg_match('/^[A-Za-z0-9_.:-]+$/D', $id) || isset($fixed[$id])) return false;
                $fixed[$id] = true;
            }
        }
        if (array_key_exists('defaultHiddenIds',$value) && ! $this->validDefaultHiddenIds($value['defaultHiddenIds'])) return false;
        if (array_key_exists('actionChoices', $value) && ! $this->validActionChoices($value['actionChoices'])) return false;
        if (isset($value['density']) && ! in_array($value['density'],['compact','standard'],true)) return false;
        if (isset($value['pageSize']) && $value['pageSize'] !== 'all' && (! is_int($value['pageSize']) || $value['pageSize'] < 1 || $value['pageSize'] > 10000)) return false;
        return true;
    }

    private function validDefaultHiddenIds(mixed $ids): bool
    {
        if (! is_array($ids) || ! array_is_list($ids) || count($ids)>4096) return false;
        $seen=[];
        foreach ($ids as $id) {
            if (! is_string($id) || strlen($id)>200 || ! preg_match('/^[A-Za-z0-9_.:-]+$/D',$id) || isset($seen[$id])) return false;
            $seen[$id]=true;
        }
        return true;
    }

    private function validActionChoices(mixed $choices): bool
    {
        if (! is_array($choices) || ! array_is_list($choices) || count($choices) > 4096) return false;
        $seen = [];
        foreach ($choices as $choice) {
            if (! is_array($choice) || count($choice) !== 2 || ! isset($choice['id']) || ! array_key_exists('visible', $choice)) return false;
            $id = $choice['id'];
            if (! is_string($id) || strlen($id) > 200 || ! preg_match('/^[A-Za-z0-9_.:-]+$/D', $id) || isset($seen[$id]) || ! is_bool($choice['visible'])) return false;
            $seen[$id] = true;
        }
        return true;
    }

    public function update(Request $request, string $namespace): JsonResponse
    {
        abort_if(str_starts_with(strtolower($namespace), 'mail.signature.') || str_starts_with(strtolower($namespace), 'mail.contacts.'),403);
        $validated = $request->validate([
            'baseRevision' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'value' => [
                'required',
                'array',
                function (string $attribute, mixed $value, $fail) use ($namespace): void {
                    $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $limit = $this->isBoundedCompactGridLayout($namespace, $value) ? 262144 : 65535;
                    if ($encoded === false || strlen($encoded) > $limit) {
                        $fail('Preference payload is too large.');
                    }
                },
            ],
        ]);
        $value = $validated['value'];
        if (str_starts_with($namespace,'grid.') && array_key_exists('actionChoices',$value)) abort_unless($this->validActionChoices($value['actionChoices']),422);
        if (str_starts_with($namespace,'grid.') && array_key_exists('defaultHiddenIds',$value)) abort_unless($this->validDefaultHiddenIds($value['defaultHiddenIds']),422);
        if (str_starts_with($namespace, 'grid.') && (array_key_exists('fixedLeftIds', $value) || array_key_exists('fixedRightIds', $value))) {
            $fixed = [];
            foreach (['fixedLeftIds','fixedRightIds'] as $key) {
                abort_unless(isset($value[$key]) && is_array($value[$key]) && array_is_list($value[$key]) && count($value[$key]) <= 4096, 422);
                foreach ($value[$key] as $id) {
                    abort_unless(is_string($id) && strlen($id) <= 200 && preg_match('/^[A-Za-z0-9_.:-]+$/D', $id) && ! isset($fixed[$id]), 422);
                    $fixed[$id] = true;
                }
            }
        }
        if ($namespace === WorkspacePreference::NAMESPACE) {
            abort_unless(($value['userId'] ?? null) === $request->user()->id, 403);
            abort_unless(($value['version'] ?? null) === 3 && is_array($value['tabs'] ?? null), 422);
            $value = app(WorkspacePreference::class)->normalize($request->user(), $value);
        }
        if (str_starts_with($namespace, 'grid.')) {
            $result = $this->preferences->putGrid($request->user(), $namespace, $value, $validated['baseRevision'] ?? null);
            return response()->json(['namespace'=>$namespace, 'value'=>$result['value'], 'revision'=>$result['revision']], $result['conflict'] ? 409 : 200);
        }
        return response()->json(['namespace' => $namespace, 'value' => $this->preferences->put($request->user(), $namespace, $value)]);
    }
}
