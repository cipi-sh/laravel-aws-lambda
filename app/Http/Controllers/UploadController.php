<?php

namespace App\Http\Controllers;

use App\Models\Upload;
use App\Support\Runtime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class UploadController extends Controller
{
    /**
     * A function's disk is read-only apart from its own /tmp: an upload must
     * go to S3 (`sudo cipi aws storage shop on` sets FILESYSTEM_DISK=s3).
     * Requests through API Gateway and Lambda carry about 4 MB at most:
     * anything larger goes from the browser to S3 with a presigned URL.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:3072', 'mimes:jpg,jpeg,png,gif,webp,pdf,txt'],
            'visibility' => ['required', 'in:public,private'],
        ]);

        $disk = config('filesystems.default');
        $file = $data['file'];

        // No 'public' visibility: Cipi's buckets have ACLs off, and the
        // bucket policy makes avatars/ readable (aws.storage.public).
        $path = Storage::disk($disk)->putFile($data['visibility'] === 'public' ? 'avatars' : 'documents', $file);

        if ($path === false) {
            return back()->withErrors([
                'file' => "The file could not be written to the '{$disk}' disk. On Lambda it must be s3: sudo cipi aws storage <app> on.",
            ]);
        }

        Upload::create([
            'disk' => $disk,
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'size' => $file->getSize(),
            'visibility' => $data['visibility'],
            'uploaded_on' => Runtime::where(),
        ]);

        return redirect()->route('dashboard')
            ->with('status', "Stored on the '{$disk}' disk as {$path}, by the ".Runtime::where().'.');
    }
}
