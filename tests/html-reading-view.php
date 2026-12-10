<?php
declare(strict_types=1);

namespace PKP\plugins { class GenericPlugin {} }
namespace APP\core { class Application { public const ASSOC_TYPE_ISSUE_GALLEY = 1, ASSOC_TYPE_SUBMISSION_FILE = 2; } }
namespace APP\file {
    class IssueFileManager {
        public function __construct(int $id) {}
        public function getFilesDir(): string { return sys_get_temp_dir() . '/'; }
        public function contentTypeToPath(int $type): string { return '.'; }
    }
}
namespace APP\observers\events { class UsageEvent { public function __construct(...$args) {} } }
namespace {
    use APP\plugins\generic\studioIntegration\StudioIntegrationPlugin;
    require dirname(__DIR__) . '/StudioIntegrationPlugin.php';
    function event($event) { $GLOBALS['reads']++; }
    function app() {
        return new class {
            public function get($service) {
                return (object)['fs' => new class {
                    public function fileExists($path) { return is_file($path); }
                    public function fileSize($path) { return filesize($path); }
                    public function read($path) { return file_get_contents($path); }
                }];
            }
        };
    }
    $reads = 0;
    $path = tempnam(sys_get_temp_dir(), 'reader-');
    $html = '<!doctype html><html lang="hu"><head><title>Lapszám</title></head><body><p>Olvasható szöveg.</p></body></html>';
    file_put_contents($path, $html);
    try {
        $plugin = new StudioIntegrationPlugin();
        $request = new class { public function getContext() { return null; } };
        $issue = new class { public function getId() { return 12; } };
        $article = new class { public function getId() { return 7; } public function getData($key) { return 9; } };
        $publication = new class { public function getId() { return 9; } };
        $galley = new class($path) {
            public string $mime = 'text/html';
            public function __construct(public string $path) {}
            public function getFileType() { return $this->mime; }
            public function getFile() { return $this; }
            public function getStoredPubId($key) { return 'omi-issue-html-12-hu'; }
            public function getLocale() { return 'hu'; }
            public function getServerFileName() { return basename($this->path); }
            public function getContentType() { return 1; }
            public function getData($key) {
                return ['urlPath' => 'omi-html-' . str_repeat('a', 40), 'publicationId' => 9,
                    'submissionId' => 7, 'path' => $this->path][$key];
            }
        };
        foreach ([['viewIssueHtml', [$request, $issue, $galley]],
            ['viewArticleHtml', [$request, $issue, $galley, $article, $publication]]] as [$method, $args]) {
            $galley->mime = 'text/html';
            ob_start();
            $handled = $plugin->$method('', $args);
            $result = ob_get_clean();
            if (!$handled || $result !== $html) throw new RuntimeException('Expected an inline semantic HTML document.');
            $galley->mime = 'application/pdf';
            if ($plugin->$method('', $args)) throw new RuntimeException('HTML reader intercepted a PDF.');
        }
        if ($reads !== 2) throw new RuntimeException('Expected one native usage event per view.');
    } finally { unlink($path); }
    echo "Issue and article HTML reading views passed.\n";
}
