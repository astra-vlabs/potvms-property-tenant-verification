<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Server-rendered PHP templates under app/Views.
 *
 * A view is plain PHP + HTML that only echoes the data it is given (always via e()).
 * Views never query the database or call services.
 *
 *   return $this->view->render('tenant/tenancies/index', ['tenancies' => $rows], 'Your tenancies');
 *
 * Every template receives `$user` (the AuthUser or null) in addition to its data.
 *
 * Layouts also receive what $layoutData returns (Bootstrap: `$chain`, the chain layer's Wallet entry and
 * dev-chain banner, App\Services\Chain\ChainMode::layoutData), computed by the caller so templates never
 * call services.
 */
final class View
{
    /**
     * @param (\Closure(?AuthUser): array<string, mixed>)|null $layoutData extra variables for the layout
     */
    public function __construct(
        private readonly string $viewPath,
        private readonly Session $session,
        private readonly Navigation $navigation,
        private readonly RequestContext $context,
        private readonly ?\Closure $layoutData = null,
    ) {
    }

    /**
     * Render a template inside a layout (the workspace shell by default) and wrap it in an HTML
     * response. Marketing pages can pass 'layouts/public'.
     *
     * @param array<string, mixed> $data
     */
    public function render(
        string $template,
        array $data = [],
        string $title = '',
        int $status = 200,
        string $layout = 'layouts/app',
    ): Response {
        return Response::html($this->renderPage($template, $data, $title, $layout), $status);
    }

    /**
     * Render a template inside a layout, returning HTML.
     *
     * @param array<string, mixed> $data
     */
    public function renderPage(string $template, array $data = [], string $title = '', string $layout = 'layouts/app'): string
    {
        $user = $this->context->user();
        $content = $this->partial($template, $data);

        return $this->partial($layout, [
            'title' => $title,
            'content' => $content,
            'nav' => $user !== null ? $this->navigation->for($user) : [],
            'currentPath' => $this->context->path(),
            'flashSuccess' => $this->session->getFlash('success'),
            'flashError' => $this->session->getFlash('error'),
            // A save whose chain step could not be prepared (ChainAutostart): why, or the call to link a wallet.
            'flashChainNotice' => $this->session->getFlash('chain_notice'),
        ] + ($this->layoutData !== null ? ($this->layoutData)($user) : []));
    }

    /**
     * Render a template on its own (no layout), e.g. a partial or a PDF body.
     *
     * @param array<string, mixed> $data
     */
    public function partial(string $template, array $data = []): string
    {
        $file = $this->resolve($template);
        $data += ['user' => $this->context->user()];
        $render = static function (string $__file, array $__data): string {
            extract($__data, EXTR_SKIP);
            ob_start();
            try {
                require $__file;
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }

            return (string) ob_get_clean();
        };

        return $render($file, $data);
    }

    private function resolve(string $template): string
    {
        if (!preg_match('#^[a-z0-9_\-/]+$#i', $template) || str_contains($template, '..')) {
            throw new \InvalidArgumentException("Invalid view name: {$template}");
        }
        $file = $this->viewPath . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("View not found: {$template}");
        }

        return $file;
    }
}
