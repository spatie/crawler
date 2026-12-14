<?php

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

switch ($uri) {
    case '/':
        header('Content-Type: text/html');
        echo '<html><body>';
        echo '<a href="/page1">Page 1</a>';
        echo '<a href="/page2">Page 2</a>';
        echo '<a href="/page3">Page 3</a>';
        echo '<a href="/slow">Slow</a>';
        echo '<a href="/page1/">Page 1 trailing slash</a>';
        echo '</body></html>';
        break;

    case '/page1':
        header('Content-Type: text/html');
        echo '<html><body><h1>Page 1</h1><a href="/page2">Page 2</a></body></html>';
        break;

    case '/page2':
        header('Content-Type: text/html');
        echo '<html><body><h1>Page 2</h1><a href="/page3">Page 3</a></body></html>';
        break;

    case '/page3':
        header('Content-Type: text/html');
        echo '<html><body><h1>Page 3</h1><a href="/page1">Page 1</a></body></html>';
        break;

    case '/slow':
        usleep(300_000);
        header('Content-Type: text/html');
        echo '<html><body><h1>Slow page</h1></body></html>';
        break;

    case '/redirect-to-page1':
        header('Location: /page1', true, 302);
        break;

    case '/link-to-404':
        header('Content-Type: text/html');
        echo '<html><body><a href="/not-found">Broken link</a></body></html>';
        break;

    case '/link-to-two-404s':
        header('Content-Type: text/html');
        echo '<html><body>';
        echo '<a href="/not-found-a">Broken A</a>';
        echo '<a href="/not-found-b">Broken B</a>';
        echo '<a href="/page1">Page 1</a>';
        echo '</body></html>';
        break;

    case '/link-to-unencoded-urls':
        header('Content-Type: text/html');
        echo '<html><body>';
        echo '<a href="/page with space">Page with space</a>';
        echo '<a href="/not found with space">Broken link with space</a>';
        echo '</body></html>';
        break;

    case '/page%20with%20space':
        header('Content-Type: text/html');
        echo '<html><body><h1>Page with space</h1></body></html>';
        break;

    case '/redirect-to-page1':
        header('Location: /page1', true, 302);
        break;

    case '/link-to-secret':
        header('Content-Type: text/html');
        echo '<html><body><a href="/secret">Secret link</a></body></html>';
        break;

    case '/secret':
        header('Content-Type: text/html');
        echo '<html><body><h1>Secret page</h1></body></html>';
        break;

    case '/deep/1':
        header('Content-Type: text/html');
        echo '<html><body><h1>Deep 1</h1><a href="/deep/2">Next</a></body></html>';
        break;

    case '/deep/2':
        header('Content-Type: text/html');
        echo '<html><body><h1>Deep 2</h1><a href="/deep/3">Next</a></body></html>';
        break;

    case '/deep/3':
        header('Content-Type: text/html');
        echo '<html><body><h1>Deep 3</h1><a href="/deep/4">Next</a></body></html>';
        break;

    case '/deep/4':
        header('Content-Type: text/html');
        echo '<html><body><h1>Deep 4</h1></body></html>';
        break;

    case '/large':
        header('Content-Type: text/html');
        echo '<html><body><a href="/page1">Page 1</a>';
        echo str_repeat('a', 1024 * 1024);
        echo '</body></html>';
        break;

    case '/robots.txt':
        header('Content-Type: text/plain');
        // Longer than a small maximum response size of pages
        echo "User-agent: *\n".str_repeat("# This line only makes the file longer.\n", 40)."Disallow: /secret\n";
        break;

    case '/slow-body':
        header('Content-Type: text/html');

        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        for ($i = 0; $i < 6; $i++) {
            echo ' ';
            flush();
            usleep(500_000);
        }
        break;

    case '/large-body':
        header('Content-Type: text/html');
        echo '<html><body><a href="/page1">Page 1</a>'.str_repeat(' ', 1024 * 1024).'</body></html>';
        break;

    case '/large-download':
        header('Content-Type: application/octet-stream');
        echo str_repeat('x', 1024 * 1024);
        break;

    case '/slow-redirect-3':
    case '/slow-redirect-2':
    case '/slow-redirect-1':
        usleep(400_000);
        $hop = (int) substr($uri, -1);
        header('Location: '.($hop > 1 ? '/slow-redirect-'.($hop - 1) : '/page1'), true, 302);
        break;

    default:
        http_response_code(404);
        header('Content-Type: text/html');
        echo '<html><body><h1>Not Found</h1></body></html>';
        break;
}
