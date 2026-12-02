<?php

namespace App\Models\Admin;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Event extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    /**
     * Flyer for the landing page: from an enabled event that is In-Progress
     * or Pending (In-Progress first, then the soonest start date), whose
     * file actually exists. Null means show the default image.
     */
    public static function landingFlyerUrl(): ?string
    {
        $candidates = static::where('active_flag', 1)
            ->whereIn('status', ['In-Progress', 'Pending'])
            ->whereNotNull('flyer_path')
            ->where('flyer_path', '!=', '')
            ->orderByRaw("CASE WHEN status = 'In-Progress' THEN 0 ELSE 1 END")
            ->orderBy('start_date')
            ->orderBy('id')
            ->pluck('flyer_path');

        foreach ($candidates as $path) {
            // Uploads are stored as "public/events/x.jpg" on the local disk,
            // i.e. "events/x.jpg" on the public disk served from /storage.
            $publicPath = Str::startsWith($path, 'public/') ? Str::after($path, 'public/') : ltrim($path, '/');

            if (Storage::disk('public')->exists($publicPath)) {
                return asset('storage/'.$publicPath);
            }
        }

        return null;
    }
}
