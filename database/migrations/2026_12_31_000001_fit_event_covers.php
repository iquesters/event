<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Iquesters\UserInterface\Support\FixedPicture;

/**
 * Covers uploaded before in the shape every page shows (16:9): the whole picture, its sides filled with
 * a blurred copy. Each is a new file beside the old one, which stays, so this can be undone. One that is
 * missing or can't be read stays as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('events')->whereNotNull('cover_image')->select('id', 'cover_image')->orderBy('id')->each(function (object $event) {
            $fitted = rescue(fn () => FixedPicture::refit($event->cover_image, 'public', 16 / 9, 1920));
            if ($fitted) {
                DB::table('events')->where('id', $event->id)->update(['cover_image' => $fitted]);
            }
        });
    }

    public function down(): void
    {
        DB::table('events')->whereNotNull('cover_image')->select('id', 'cover_image')->orderBy('id')->each(function (object $event) {
            $original = FixedPicture::original($event->cover_image);
            if ($original && Storage::disk('public')->exists($original)) {
                DB::table('events')->where('id', $event->id)->update(['cover_image' => $original]);
                Storage::disk('public')->delete($event->cover_image);
            }
        });
    }
};
