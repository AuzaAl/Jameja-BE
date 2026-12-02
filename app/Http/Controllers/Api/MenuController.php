<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\MenuResource;
use App\Models\Menu;
use App\Services\Storage\MenuPhotoStorage;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MenuController
{
    public function index(Request $request): JsonResponse
    {
        $menus = Menu::query()
            ->with('category')
            ->when($request->filled('category_id'), fn ($query) => $query->where('menu_category_id', $request->integer('category_id')))
            ->when($request->filled('station'), fn ($query) => $query->where('station', $request->string('station')->toString()))
            ->when($request->has('is_available'), fn ($query) => $query->where('is_available', $request->boolean('is_available')))
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = '%'.$request->string('search')->toString().'%';

                $query->whereLike('name', $search, caseSensitive: false);
            })
            ->orderBy('name')
            ->get();

        return ApiResponse::success(
            MenuResource::collection($menus),
            'Daftar menu.',
        );
    }

    public function show(Menu $menu): JsonResponse
    {
        $menu->load('category');

        return ApiResponse::success(
            new MenuResource($menu),
            'Detail menu.',
        );
    }

    public function store(Request $request): JsonResponse
    {
        $categoryId = $request->integer('menu_category_id');

        $validated = $request->validate([
            'menu_category_id' => ['required', 'integer', 'exists:menu_categories,id'],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('menus')->where(fn ($query) => $query->where('menu_category_id', $categoryId)),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'is_available' => ['sometimes', 'boolean'],
        ]);

        $validated['is_available'] = $request->boolean('is_available', true);

        $menu = Menu::query()->create($validated)->load('category');

        return ApiResponse::created(
            new MenuResource($menu),
            'Menu berhasil dibuat.',
        );
    }

    public function update(Request $request, Menu $menu): JsonResponse
    {
        if ($request->has('menu_category_id') && ! $request->has('name')) {
            $request->merge(['name' => $menu->name]);
        }

        $categoryId = $request->integer('menu_category_id', (int) $menu->menu_category_id);

        $validated = $request->validate([
            'menu_category_id' => ['sometimes', 'required', 'integer', 'exists:menu_categories,id'],
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('menus')
                    ->where(fn ($query) => $query->where('menu_category_id', $categoryId))
                    ->ignore($menu->id),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'price' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000000'],
            'is_available' => ['sometimes', 'boolean'],
        ]);

        if ($request->has('is_available')) {
            $validated['is_available'] = $request->boolean('is_available');
        }

        $menu->update($validated);

        return ApiResponse::success(
            new MenuResource($menu->refresh()->load('category')),
            'Menu berhasil diperbarui.',
        );
    }

    public function updateAvailability(Request $request, Menu $menu): JsonResponse
    {
        $validated = $request->validate([
            'is_available' => ['required', 'boolean'],
        ]);

        $menu->update([
            'is_available' => (bool) $validated['is_available'],
        ]);

        return ApiResponse::success(
            new MenuResource($menu->refresh()->load('category')),
            'Ketersediaan menu berhasil diperbarui.',
        );
    }

    public function destroy(Menu $menu, MenuPhotoStorage $photoStorage): JsonResponse
    {
        $photoStorage->delete($menu->photo_path);
        $menu->delete();

        return ApiResponse::noContent('Menu berhasil dihapus.');
    }

    public function storePhoto(
        Request $request,
        Menu $menu,
        MenuPhotoStorage $photoStorage,
    ): JsonResponse {
        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $photo = $request->file('photo');

        if ($photo === null) {
            return ApiResponse::validationError([
                'photo' => ['Foto menu wajib diunggah.'],
            ]);
        }

        $oldPath = $menu->photo_path;
        $path = $photoStorage->store($photo, (int) $menu->id);

        $menu->update(['photo_path' => $path]);
        $photoStorage->delete($oldPath);

        return ApiResponse::success(
            new MenuResource($menu->refresh()->load('category')),
            'Foto menu berhasil diunggah.',
        );
    }

    public function destroyPhoto(Menu $menu, MenuPhotoStorage $photoStorage): JsonResponse
    {
        $photoStorage->delete($menu->photo_path);
        $menu->update(['photo_path' => null]);

        return ApiResponse::success(
            new MenuResource($menu->refresh()->load('category')),
            'Foto menu berhasil dihapus.',
        );
    }
}
