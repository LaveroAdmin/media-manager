<?php

namespace LaveroAdmin\Admin\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Adapter\Local;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LaveroAdmin\Admin\Exception\Handler;
use LaveroAdmin\Admin\Extension;

/**
 * Class MediaManager.
 */
class MediaManager extends Extension
{
    use BootExtension;

    protected $v;

    /**
     * @var string
     */
    protected $path = '/';

    /**
     * @var \Illuminate\Filesystem\FilesystemAdapter
     */
    protected $storage;

    /**
     * @var
     */
    protected $adapter;

    /**
     * @var bool
     */
    protected $disk_has_url = false;

    /**
     * @var string|null
     */
    public $select_fn = null;

    /**
     * Default list of denied executable or active-content upload extensions.
     *
     * @var array<int, string>
     */
    protected static array $defaultDeniedExtensions = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar',
        'htaccess', 'htpasswd', 'shtml', 'cgi', 'pl', 'py', 'sh', 'bash',
        'exe', 'bat', 'cmd', 'com', 'js', 'mjs', 'html', 'htm', 'xhtml',
        'svg', 'svgz', 'jsp', 'asp', 'aspx',
    ];

    /**
     * @var Url
     */
    protected $disk_url = '';

    /**
     * @var array
     */
    protected $fileTypes = [
        'image' => 'png|jpg|jpeg|tmp|gif',
        'word'  => 'doc|docx',
        'ppt'   => 'ppt|pptx',
        'pdf'   => 'pdf',
        'code'  => 'php|js|java|python|ruby|go|c|cpp|sql|m|h|json|html|aspx',
        'zip'   => 'zip|tar\.gz|rar|rpm',
        'txt'   => 'txt|pac|log|md',
        'audio' => 'mp3|wav|flac|3pg|aa|aac|ape|au|m4a|mpc|ogg',
        'video' => 'mkv|rmvb|flv|mp4|avi|wmv|rm|asf|mpeg',
    ];

    /**
     * MediaManager constructor.
     *
     * @param string $path
     */
    public function __construct($path = '/')
    {
        $this->v    = 8;

        $this->initStorage();
        $this->path = $this->sanitizeRelativePath((string) $path);
    }

    /**
     * Reject null bytes and parent-directory traversal segments in a relative path.
     *
     * @param string $path Candidate relative storage path.
     *
     * @return string
     *
     * @throws \InvalidArgumentException When the path contains traversal sequences.
     */
    protected function sanitizeRelativePath(string $path): string
    {
        $path = str_replace(["\0", '\\'], ['', '/'], $path);
        $segments = explode('/', $path);
        $clean = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new \InvalidArgumentException('Invalid path traversal segment.');
            }
            $clean[] = $segment;
        }

        return $clean ? '/'.implode('/', $clean) : '/';
    }

    /**
     * Return the canonical storage root path.
     *
     * @return string
     *
     * @throws \RuntimeException When the storage root cannot be resolved.
     */
    protected function getStorageRoot(): string
    {
        $root = ($this->v >= 9 || method_exists($this->storage, 'path'))
            ? $this->storage->path('')
            : $this->storage->getDriver()->getAdapter()->applyPathPrefix('');

        $realRoot = realpath($root);
        if ($realRoot === false) {
            throw new \RuntimeException('Storage root directory does not exist.');
        }

        return rtrim($realRoot, DIRECTORY_SEPARATOR);
    }

    private function getAdapter()
    {
        if (method_exists($this->storage, 'getAdapter')) {
            // laravel >= 9 (including 10, 11, 12, 13)
            $this->v = 9;

            return $this->storage->getAdapter();
        } else {
            // laravel <= 8
            $this->v = 8;

            return $this->storage->getDriver()->getAdapter();
        }
    }

    private function initStorage()
    {
        $disk   = static::config('disk');
        $config = config('filesystems.disks.'.$disk);

        if (!empty($config['url'])) {
            $this->disk_has_url = true;
            $this->disk_url     = $config['url'];
        }

        $this->storage = Storage::disk($disk);
        $this->adapter = $this->getAdapter();

        if (!$this->adapter instanceof LocalFilesystemAdapter && !(class_exists(Local::class) && $this->adapter instanceof Local)) {
            Handler::error(trans('lavero-admin-media::media.error'), trans('lavero-admin-media::media.only_local_storage'));
        }
    }

    public function ls()
    {
        if (!$this->exists()) {
            Handler::error(trans('lavero-admin-media::media.error'), trans('lavero-admin-media::media.not_exists', ['path' => $this->path]));

            return [];
        }

        $files = $this->storage->files($this->path);

        $directories = $this->storage->directories($this->path);

        return $this->formatDirectories($directories)
            ->merge($this->formatFiles($files))
            ->sort(function ($item) {
                return $item['name'];
            })->all();
    }

    /**
     * Get canonical full path inside the configured storage root.
     *
     * @param string $path
     *
     * @return string
     *
     * @throws \InvalidArgumentException When the path escapes the storage root.
     */
    protected function getFullPath($path)
    {
        $relative = $this->sanitizeRelativePath((string) $path);
        $trimmed = ltrim($relative, '/');
        $root = $this->getStorageRoot();

        $rawFull = ($this->v >= 9 || method_exists($this->storage, 'path'))
            ? $this->storage->path($trimmed)
            : $this->storage->getDriver()->getAdapter()->applyPathPrefix($trimmed);

        $real = realpath($rawFull);
        if ($real !== false) {
            if ($real !== $root && strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) {
                throw new \InvalidArgumentException('Path escapes storage root.');
            }

            return $real;
        }

        // For non-existent targets (e.g. new uploads/conversions), verify the parent directory.
        $parent = realpath(dirname($rawFull));
        if ($parent === false || ($parent !== $root && strpos($parent, $root . DIRECTORY_SEPARATOR) !== 0)) {
            throw new \InvalidArgumentException('Path escapes storage root.');
        }

        return $parent . DIRECTORY_SEPARATOR . basename($rawFull);
    }

    public function download()
    {
        $fullPath = $this->getFullPath($this->path);

        if (File::isFile($fullPath)) {
            return response()->download($fullPath);
        }

        return response('', 404);
    }

    public function delete($path)
    {
        $paths = is_array($path) ? $path : func_get_args();

        foreach ($paths as $item) {
            $safePath = ltrim($this->sanitizeRelativePath((string) $item), '/');
            if ($safePath === '') {
                continue;
            }
            $fullPath = $this->getFullPath($safePath);

            if (is_file($fullPath)) {
                $this->storage->delete($safePath);
            } else {
                $this->storage->deleteDirectory($safePath);
            }
        }

        return true;
    }

    public function move($new)
    {
        $safeFrom = ltrim($this->sanitizeRelativePath((string) $this->path), '/');
        $safeTo = ltrim($this->sanitizeRelativePath((string) $new), '/');
        if ($safeFrom === '' || $safeTo === '') {
            throw new \InvalidArgumentException('Invalid source or destination path.');
        }

        return $this->storage->move($safeFrom, $safeTo);
    }

    /**
     * Validate and store uploaded files in the current directory.
     *
     * @param UploadedFile[] $files
     *
     * @return bool
     */
    public function upload($files = [])
    {
        if (!is_array($files)) {
            $files = $files instanceof UploadedFile ? [$files] : [];
        }

        $configuredDenied = static::config('denied_extensions');
        $denied = is_array($configuredDenied)
            ? array_map(fn ($e) => strtolower(ltrim(trim((string) $e), '.')), $configuredDenied)
            : static::$defaultDeniedExtensions;
        $configuredAllowed = static::config('allowed_extensions');
        $allowed = is_array($configuredAllowed) && !empty($configuredAllowed)
            ? array_map(fn ($e) => strtolower(ltrim(trim((string) $e), '.')), $configuredAllowed)
            : null;

        $targetDir = ltrim($this->sanitizeRelativePath((string) $this->path), '/');

        foreach ($files as $file) {
            if (!($file instanceof UploadedFile) || !$file->isValid()) {
                continue;
            }

            $originalName = basename(str_replace(["\0", '\\', '/'], '', (string) $file->getClientOriginalName()));
            $originalName = preg_replace('/[\x00-\x1F\x7F]+/', '', $originalName) ?? '';
            $originalName = ltrim($originalName, '.');
            if ($originalName === '') {
                throw new \InvalidArgumentException('Invalid uploaded file name.');
            }

            $clientExt = strtolower((string) $file->getClientOriginalExtension());
            $guessedExt = strtolower((string) ($file->guessExtension() ?: ''));

            if ($allowed !== null) {
                if (($clientExt === '' || !in_array($clientExt, $allowed, true))
                    || ($guessedExt !== '' && !in_array($guessedExt, $allowed, true))
                ) {
                    throw new \InvalidArgumentException("File type [.{$clientExt}] is not allowed.");
                }
            } else {
                if (($clientExt !== '' && in_array($clientExt, $denied, true))
                    || ($guessedExt !== '' && in_array($guessedExt, $denied, true))
                ) {
                    throw new \InvalidArgumentException("File type [.{$clientExt}] is not allowed.");
                }
            }

            $this->storage->putFileAs($targetDir, $file, $originalName);
        }

        return true;
    }

    public function newFolder($name)
    {
        $cleanName = trim(str_replace(["\0", '\\', '/'], '', (string) $name));
        if ($cleanName === '' || $cleanName === '.' || $cleanName === '..') {
            throw new \InvalidArgumentException('Invalid folder name.');
        }

        $path = ltrim($this->sanitizeRelativePath(rtrim($this->path, '/').'/'.$cleanName), '/');

        return $this->storage->makeDirectory($path);
    }

    public function exists()
    {
        $path = $this->getFullPath($this->path);

        return file_exists($path);
    }

    /**
     * @return array
     */
    public function urls()
    {
        return [
            'path'       => $this->path,
            'index'      => route('media-index'),
            'move'       => route('media-move'),
            'delete'     => route('media-delete'),
            'upload'     => route('media-upload'),
            'new-folder' => route('media-new-folder'),
        ];
    }

    public function formatFiles($files = [])
    {
        $files = array_map(function ($file) {
            return [
                'download' => route('media-download', compact('file')),
                'icon'     => '',
                'name'     => $file,
                'preview'  => $this->getFilePreview($file),
                'isDir'    => false,
                'size'     => $this->getFilesize($file),
                'link'     => route('media-download', compact('file')),
                'url'      => $this->storage->url($file),
                'time'     => $this->getFileChangeTime($file),
            ];
        }, $files);

        return collect($files);
    }

    public function formatDirectories($dirs = [])
    {
        $view = in_array(request('view'), ['table', 'list'], true) ? request('view') : 'table';

        $dirs = array_map(function ($dir) use ($view) {
            $link = route('media-index', [
                'path'   => '/'.trim($dir, '/'),
                'view'   => $view,
                'select' => request('select'),
                'fn'     => $this->select_fn,
            ]);
            $escapedLink = e($link);

            return [
                'download' => '',
                'icon'     => '',
                'name'     => $dir,
                'preview'  => "<a href=\"{$escapedLink}\"><span class=\"file-icon text-primary\"><i class=\"icon-folder\"></i></span></a>",
                'isDir'    => true,
                'size'     => '',
                'link'     => $link,
                'url'      => $this->storage->url($dir),
                'time'     => $this->getFileChangeTime($dir),
            ];
        }, $dirs);

        return collect($dirs);
    }

    public function navigation()
    {
        $folders = explode('/', $this->path);

        $folders = array_filter($folders);

        $path = '';

        $navigation = [];

        foreach ($folders as $folder) {
            $path = rtrim($path, '/').'/'.$folder;

            $navigation[] = [
                'name' => $folder,
                'url'  => route('media-index', ['path' => $path]),
            ];
        }

        return $navigation;
    }

    public function getFilePreview($file)
    {
        switch ($this->detectFileType($file)) {
            case 'image':
                if ($this->disk_has_url) {
                    $url     = e($this->storage->url($file));
                    $preview = "<span class=\"file-icon has-img\"><img src=\"{$url}\" alt=\"Attachment\"></span>";
                } else {
                    $preview = '<span class="file-icon"><i class="icon-file-image"></i></span>';
                }
                break;

            case 'pdf':
                $preview = '<span class="file-icon"><i class="icon-file-pdf"></i></span>';
                break;

            case 'zip':
                $preview = '<span class="file-icon"><i class="icon-file-archive"></i></span>';
                break;

            case 'word':
                $preview = '<span class="file-icon"><i class="icon-file-word"></i></span>';
                break;

            case 'ppt':
                $preview = '<span class="file-icon"><i class="icon-file-powerpoint"></i></span>';
                break;

            case 'xls':
                $preview = '<span class="file-icon"><i class="icon-file-excel"></i></span>';
                break;

            case 'txt':
                $preview = '<span class="file-icon"><i class="icon-file-text"></i></span>';
                break;

            case 'code':
                $preview = '<span class="file-icon"><i class="icon-code"></i></span>';
                break;

            default:
                $preview = '<span class="file-icon"><i class="icon-file"></i></span>';
        }

        return $preview;
    }

    protected function detectFileType($file)
    {
        $extension = File::extension($file);

        foreach ($this->fileTypes as $type => $regex) {
            if (preg_match("/^($regex)$/i", $extension) !== 0) {
                return $type;
            }
        }

        return false;
    }

    public function getFilesize($file)
    {
        $bytes = filesize($this->getFullPath($file));

        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

        for ($i = 0; $bytes > 1024; $i++) {
            $bytes /= 1024;
        }

        return round($bytes, 2).' '.$units[$i];
    }

    public function getFileChangeTime($file)
    {
        $time = filectime($this->getFullPath($file));

        return date('Y-m-d H:i:s', $time);
    }

    /**
     * Resize and/or convert an image to WebP using Intervention Image or GD fallback.
     *
     * @param int $maxWidth
     * @param int $maxHeight
     * @param bool $toWebp
     * @return string Relative path of resulting file
     */
    public function processImage(int $maxWidth = 0, int $maxHeight = 0, bool $toWebp = false): string
    {
        if ($this->detectFileType($this->path) !== 'image') {
            throw new \InvalidArgumentException('Selected file is not a supported image.');
        }

        $sourceFull = $this->getFullPath($this->path);
        if (!is_file($sourceFull)) {
            throw new \RuntimeException(trans('lavero-admin-media::media.not_exists', ['path' => $this->path]));
        }

        $ext = strtolower(pathinfo($this->path, PATHINFO_EXTENSION));
        $targetRelative = ($toWebp && $ext !== 'webp')
            ? preg_replace('/\.[^.]+$/', '.webp', $this->path)
            : $this->path;
        $targetFull = $this->getFullPath($targetRelative);

        // Try Intervention Image v3/v4 if available
        if (class_exists(\Intervention\Image\ImageManager::class)) {
            try {
                $manager = \Intervention\Image\ImageManager::gd();
                $image = $manager->read($sourceFull);
                if ($maxWidth > 0 || $maxHeight > 0) {
                    $image->scaleDown(
                        width: $maxWidth > 0 ? $maxWidth : null,
                        height: $maxHeight > 0 ? $maxHeight : null
                    );
                }
                if ($toWebp) {
                    $image->toWebp(85)->save($targetFull);
                } else {
                    $image->save($targetFull);
                }

                return $targetRelative;
            } catch (\Throwable) {
                // Fall through to native GD
            }
        }

        if (!function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('PHP GD extension is required for image processing.');
        }

        $raw = file_get_contents($sourceFull);
        $img = $raw !== false ? @imagecreatefromstring($raw) : false;
        if ($img === false) {
            throw new \RuntimeException('Unable to decode image.');
        }

        try {
            $origW = imagesx($img);
            $origH = imagesy($img);
            $newW = $origW;
            $newH = $origH;

            if ($maxWidth > 0 && $newW > $maxWidth) {
                $newH = (int) round($newH * ($maxWidth / $newW));
                $newW = $maxWidth;
            }
            if ($maxHeight > 0 && $newH > $maxHeight) {
                $newW = (int) round($newW * ($maxHeight / $newH));
                $newH = $maxHeight;
            }

            if ($newW !== $origW || $newH !== $origH) {
                $resized = imagescale($img, max(1, $newW), max(1, $newH));
                if ($resized !== false) {
                    imagedestroy($img);
                    $img = $resized;
                }
            }

            imagepalettetotruecolor($img);
            imagealphablending($img, true);
            imagesavealpha($img, true);

            if ($toWebp) {
                if (!function_exists('imagewebp')) {
                    throw new \RuntimeException('GD WebP support is not enabled on this server.');
                }
                imagewebp($img, $targetFull, 85);
            } elseif ($ext === 'png') {
                imagepng($img, $targetFull, 6);
            } elseif ($ext === 'gif') {
                imagegif($img, $targetFull);
            } elseif ($ext === 'webp' && function_exists('imagewebp')) {
                imagewebp($img, $targetFull, 85);
            } else {
                imagejpeg($img, $targetFull, 88);
            }
        } finally {
            imagedestroy($img);
        }

        return $targetRelative;
    }
}
