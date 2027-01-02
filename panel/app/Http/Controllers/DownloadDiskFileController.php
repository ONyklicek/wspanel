<?php

namespace App\Http\Controllers;

use App\Actions\Server\ManageDiskFiles;
use App\Services\Agent\AgentException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DownloadDiskFileController
{
    /** Streams a file of a data disk (fetched by the agent) and deletes the copy. */
    public function __invoke(Request $request, ManageDiskFiles $files): BinaryFileResponse
    {
        $path = $request->string('path')->toString();
        abort_if($path === '' || strlen($path) > 4096, 404);
        try {
            $local = $files->download($request->string('disk')->toString(), $path);
        } catch (AgentException $e) {
            abort(404, $e->getMessage());
        }

        return response()->download($local, basename($path))->deleteFileAfterSend();
    }
}
