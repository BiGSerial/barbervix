<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Users\SaveUserPhoto;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\UserPhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Foto de perfil da própria conta (1.19b). */
final class PhotoController extends Controller
{
    public function __construct(private readonly SaveUserPhoto $photos) {}

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            // SVG fica de fora de propósito: pode carregar script (P1).
            'photo' => ['required', File::types(['png', 'jpg', 'jpeg', 'webp'])->max(5 * 1024),
                'dimensions:min_width=128,min_height=128,max_width=6000,max_height=6000'],
        ], ['photo.dimensions' => 'A foto precisa ter entre 128 e 6000 pixels de lado.']);
        /** @var UploadedFile $file */
        $file = $request->file('photo');

        return $this->respond($this->photos->store($this->user($request), $file));
    }

    public function destroy(Request $request): JsonResponse
    {
        return $this->respond($this->photos->remove($this->user($request)));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['visibility' => ['required', Rule::in(SaveUserPhoto::VISIBILITIES)]]);

        return $this->respond($this->photos->visibility($this->user($request), (string) $data['visibility']));
    }

    /** Servida só com link assinado (middleware `signed`), tipo fixo (P3). */
    public function show(string $user): Response
    {
        $model = User::query()->find($user);
        if ($model === null || $model->photo_path === null || ! Storage::disk(SaveUserPhoto::DISK)->exists($model->photo_path)) {
            throw new NotFoundHttpException;
        }

        return Storage::disk(SaveUserPhoto::DISK)->response($model->photo_path, 'foto.jpg', [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, mixed> */
    public static function describe(User $user): array
    {
        return ['photo_url' => UserPhoto::url($user), 'photo_visibility' => $user->photo_visibility];
    }

    private function respond(User $user): JsonResponse
    {
        return response()->json(['data' => self::describe($user)]);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
