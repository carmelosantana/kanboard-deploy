<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Core\Controller\Runner;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Middleware\ApplicationAuthorizationMiddleware;
use Kanboard\Middleware\ProjectAuthorizationMiddleware;
use KanboardTests\units\Base;

require_once 'tests/units/Base.php';

abstract class DeployPageTestCase extends Base
{
    use DeployHarness;

    protected function bootPage(string $uri = '/'): void
    {
        $this->setPageRequest($uri);
        $this->container['route']->enable();
        $this->setUpDeploy();
    }

    protected function signIn(string $user): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($this->users[$user]));
    }

    protected function projectId(): int
    {
        return $this->project;
    }

    protected function setPageRequest(string $uri, ?array $post = null): void
    {
        $query = parse_url($uri, PHP_URL_QUERY) ?? '';
        parse_str($query, $params);
        $this->container['request'] = new Request($this->container, [
            'REQUEST_URI' => $uri,
            'QUERY_STRING' => $query,
            'REQUEST_METHOD' => $post === null ? 'GET' : 'POST',
            'SCRIPT_NAME' => '/index.php',
            'PHP_SELF' => '/index.php',
        ], $params, $post ?? []);
    }

    /** @return array{int, string, ?string} */
    protected function dispatch(string $uri, string $user, ?array $post = null): array
    {
        $this->signIn($user);
        if ($post !== null && ! array_key_exists('csrf_token', $post)) {
            $post['csrf_token'] = $this->container['token']->getCSRFToken();
        }
        $this->setPageRequest($uri, $post);
        $this->container['response'] = $response = new class ($this->container) extends Response {
            public int $code = 200;
            public string $body = '';
            public ?string $redirect = null;

            public function withStatusCode($statusCode)
            {
                $this->code = $statusCode;
                return parent::withStatusCode($statusCode);
            }

            public function withBody($body)
            {
                $this->body = $body;
                return parent::withBody($body);
            }

            public function withHeader($header, $value)
            {
                if ($header === 'Location' || $header === 'X-Ajax-Redirect') {
                    $this->redirect = $value;
                    if ($header === 'Location' && $this->code === 200) {
                        $this->code = 302;
                    }
                }
                return parent::withHeader($header, $value);
            }

            public function send()
            {
            }
        };

        $this->container['router']->dispatch();
        (new class ($this->container) extends Runner {
            protected function executeMiddleware()
            {
                $application = new ApplicationAuthorizationMiddleware($this->container);
                $application->setNextMiddleware(new ProjectAuthorizationMiddleware($this->container));
                $application->execute();
            }
        })->execute();

        return [$response->code, $response->body, $response->redirect];
    }
}
