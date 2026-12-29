<?php

namespace App\Http\Controllers;

use App\Models\{Setting, User};
use App\Support\{Audit, R35Branding};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SalesStationeryController extends Controller
{
    // Deliberately outside the generic settings registry and bootstrap payload.
    private const KEY = 'sales-stationery';
    private const IMAGES = ['newLogo' => 'head', 'newMark' => 'sheet'];
    private const MAX_IMAGE_BYTES = 200 * 1024;

    private function editable(User $user): bool
    {
        abort_unless($user->active && !$user->must_change, 403);
        if ($user->root() || $user->globalPermission('systemCustomization')) return true;
        abort_unless($user->allows('sales', 'view'), 403);

        return $user->allows('sales', 'edit');
    }

    private function respond(?Setting $row, bool $editable): JsonResponse
    {
        $value = $row?->value;
        $styles = $value['styles'] ?? null;
        foreach ($styles ?? [] as $key => $profile) {
            foreach (self::IMAGES as $field => $mode) {
                if (isset($profile[$field])) {
                    $styles[$key][$field] = $value['images'][$profile[$field]];
                }
            }
        }

        return $this->ok([
            '_version' => $row?->version ?? 0, 'canEdit' => $editable, 'styles' => $styles,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request): JsonResponse
    {
        $editable = $this->editable($request->user());

        return $this->respond(Setting::find(self::KEY), $editable);
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless($this->editable($request->user()), 403, 'لا تملك صلاحية تعديل مطبوعات المبيعات.');
        $data = $request->validate([
            '_version' => 'required|integer|min:0',
            'styles' => 'required|array:quote,first,middle,last|required_array_keys:quote,first,middle,last',
            'styles.*' => 'required|array:head,sheet,foot,inset,memo,contact,newLogo,newMark',
            'styles.*.head' => 'required|string|in:brand,simple,custom,none',
            'styles.*.sheet' => 'required|string|in:brand,plain,custom',
            'styles.*.foot' => 'required|string|in:brand,short,custom,none',
            'styles.*.inset' => ['required', 'string', 'regex:/\A(?:0|0\.044|-0\.025)\z/'],
            'styles.*.memo' => 'present|nullable|string|max:50',
            'styles.*.contact' => 'present|nullable|string|max:90',
            'styles.*.newLogo' => 'sometimes|nullable|string|max:273108',
            'styles.*.newMark' => 'sometimes|nullable|string|max:273108',
        ]);
        $styles = $data['styles'];
        $images = [];
        foreach ($styles as $key => $profile) {
            $styles[$key]['memo'] ??= '';
            $styles[$key]['contact'] ??= '';
            foreach (self::IMAGES as $field => $mode) {
                unset($styles[$key][$field]);
                if ($profile[$mode] !== 'custom') continue;
                $url = $profile[$field] ?? '';
                try {
                    $image = R35Branding::decode($url);
                } catch (\InvalidArgumentException $e) {
                    throw ValidationException::withMessages(["styles.$key.$field" => 'اختر صورة PNG أو JPEG أو WebP صالحة.']);
                }
                if (strlen($image['bytes']) > self::MAX_IMAGE_BYTES) {
                    throw ValidationException::withMessages(["styles.$key.$field" => 'حجم الصورة يتجاوز 200 كيلوبايت.']);
                }
                // One asset per distinct upload, even when copied to all contract pages.
                $styles[$key][$field] = $image['hash'];
                $images[$image['hash']] = $url;
            }
        }

        $row = DB::transaction(function () use ($request, $data, $styles, $images) {
            DB::table('app_locks')->where('id', 'business')->increment('revision');
            $row = Setting::whereKey(self::KEY)->lockForUpdate()->first();
            $version = $row?->version ?? 0;
            $before = $row?->value['styles'] ?? null;
            abort_unless((int) $data['_version'] === $version, 409,
                'عدّل مستخدم آخر هوية المطبوعات. أعد فتح الإعدادات قبل الحفظ.');
            $row ??= new Setting(['id' => self::KEY]);
            $row->value = ['styles' => $styles, 'images' => $images];
            $row->version = $version + 1;
            $row->save();
            Audit::record($request->user(), 'sales', self::KEY, self::KEY, 'update',
                $before, $styles, null, 'تعديل هوية مطبوعات المبيعات');

            return $row;
        }, 3);

        return $this->respond($row, true);
    }
}
