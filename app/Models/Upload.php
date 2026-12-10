<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Throwable;

class Upload extends Model
{
    protected $fillable = [
        'disk',
        'path',
        'original_name',
        'size',
        'visibility',
        'uploaded_on',
    ];

    /**
     * Cipi's buckets have ACLs off: what anyone may read sits under a public
     * prefix (avatars/, see aws.storage.public in cipi.yml) and gets a plain
     * URL; everything else gets a signed URL that expires.
     */
    public function url(): ?string
    {
        try {
            $disk = Storage::disk($this->disk);

            if ($this->visibility === 'public' && config("filesystems.disks.{$this->disk}.driver") === 's3') {
                return $disk->url($this->path);
            }

            return $disk->temporaryUrl($this->path, now()->addMinutes(10));
        } catch (Throwable) {
            return null;
        }
    }
}
