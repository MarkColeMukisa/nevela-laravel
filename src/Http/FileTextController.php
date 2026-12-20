<?php

namespace Nevela\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Nevela\Laravel\Assistant\Assistant;
use Nevela\Laravel\Assistant\FileText;
use Nevela\Laravel\Assistant\FileTextRefused;
use Nevela\Laravel\Media\Uploads;

/**
 * PUT _nevela/uploads/text: a file's text, for the assistant (Assistant\FileText). For a
 * spreadsheet or a PDF to go with a message, or into the knowledge base, from the dashboard or
 * the phone. Nothing is kept: the app shows what was read, and the person sends it on.
 *
 * The file is the request's body (the dashboard, ?name=), or a form's "file" part (the phone,
 * a POST with _method=PUT), as with any upload.
 */
final class FileTextController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(Assistant::ready(), 404);
        abort_unless(Assistant::mayUse($request->user()), 403, 'Reading files for the assistant is for staff.');

        $part = $request->file('file');
        if ($part instanceof UploadedFile) {
            $name = self::name((string) $request->query('name', $part->getClientOriginalName() ?: 'file'));
            if (! $part->isValid()) {
                return self::refuse(422, "{$name} didn't arrive whole, or is larger than this server takes from a form (upload_max_filesize is ".ini_get('upload_max_filesize').').');
            }
            if ((int) $part->getSize() > FileText::MAX_BYTES) {
                return self::tooLarge($name);
            }
            $in = fopen($part->getRealPath(), 'rb');
        } else {
            $name = self::name((string) $request->query('name', 'file'));
            if ((int) $request->header('Content-Length', '0') > FileText::MAX_BYTES) {
                return self::tooLarge($name);
            }
            $in = $request->getContent(true);
        }

        // Copied with the limit enforced as it arrives: a declared length is not to be relied on.
        $path = Uploads::scratchFile();
        try {
            $out = fopen($path, 'wb');
            try {
                $written = stream_copy_to_stream($in, $out, FileText::MAX_BYTES + 1);
            } finally {
                fclose($out);
            }
            if ($written === false || $written === 0) {
                return self::refuse(422, "{$name} arrived empty. Try again.");
            }
            if ($written > FileText::MAX_BYTES) {
                return self::tooLarge($name);
            }
            try {
                $text = FileText::read($path, $name);
            } catch (FileTextRefused $refused) {
                return self::refuse(422, $refused->getMessage());
            }
        } finally {
            @unlink($path);
        }

        return response()->json(['data' => ['name' => $name, 'text' => $text, 'characters' => mb_strlen($text)]]);
    }

    private static function name(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));

        return mb_substr($name === '' ? 'file' : $name, 0, 200);
    }

    private static function tooLarge(string $name): JsonResponse
    {
        return self::refuse(413, "{$name} is larger than the ".(FileText::MAX_BYTES / 1024 / 1024).' MB this reads.');
    }

    private static function refuse(int $status, string $message): JsonResponse
    {
        return response()->json(['error' => $message, 'code' => 'FILE_NOT_READ'], $status);
    }
}
