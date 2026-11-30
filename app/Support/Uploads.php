<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/** Turns PHP's upload error codes into messages that say what actually went wrong. */
class Uploads
{
    public static function message(UploadedFile $file): string
    {
        $max = ini_get('upload_max_filesize');
        $post = ini_get('post_max_size');
        $size = $file->getSize() ? ' ('.round($file->getSize() / 1048576, 1).' MB)' : '';

        return match ($file->getError()) {
            UPLOAD_ERR_INI_SIZE => "The file{$size} is larger than this server accepts. The server limit is {$max} (upload_max_filesize in php.ini). "
                .'An administrator needs to raise upload_max_filesize and post_max_size, or use a smaller file.',
            UPLOAD_ERR_FORM_SIZE => 'The file is larger than the form allows.',
            UPLOAD_ERR_PARTIAL => 'The upload was interrupted before it finished. Check the connection and try again.',
            UPLOAD_ERR_NO_FILE => 'No file was received. Choose the file again.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server has no temporary folder for uploads (upload_tmp_dir in php.ini). Contact the administrator.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not save the upload: the disk may be full or the temporary folder is not writable.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension on the server stopped the upload.',
            default => "The file could not be uploaded (server limits: upload_max_filesize {$max}, post_max_size {$post}).",
        };
    }

    public static function postTooLargeMessage(): string
    {
        return 'The upload is larger than the server accepts. The server limit is '.ini_get('post_max_size')
            .' (post_max_size in php.ini). An administrator needs to raise post_max_size and upload_max_filesize, or use a smaller file.';
    }
}
