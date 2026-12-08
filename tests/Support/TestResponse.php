<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Response;
use PHPUnit\Framework\Assert;

/**
 * Assertion helpers around a Response returned by the in-process kernel.
 */
final class TestResponse
{
    public function __construct(public readonly Response $response, private readonly FeatureTestCase $test)
    {
    }

    public function status(): int
    {
        return $this->response->status();
    }

    public function body(): string
    {
        return $this->response->body();
    }

    public function assertStatus(int $status): self
    {
        $excerpt = mb_substr(strip_tags($this->body()), 0, 1500);
        Assert::assertSame($status, $this->status(), "Expected HTTP {$status}, got {$this->status()}.\n" . $excerpt);

        return $this;
    }

    public function assertOk(): self
    {
        return $this->assertStatus(200);
    }

    public function assertForbidden(): self
    {
        return $this->assertStatus(403);
    }

    public function assertNotFound(): self
    {
        return $this->assertStatus(404);
    }

    /**
     * Assert a redirect, optionally to an exact application path (e.g. "/login").
     */
    public function assertRedirect(?string $path = null): self
    {
        $excerpt = mb_substr(strip_tags($this->body()), 0, 800);
        Assert::assertContains($this->status(), [301, 302, 303, 307, 308], "Expected a redirect, got {$this->status()}.\n" . $excerpt);
        if ($path !== null) {
            Assert::assertSame($path, $this->redirectPath(), 'Unexpected redirect target.');
        }

        return $this;
    }

    public function redirectPath(): ?string
    {
        $location = $this->response->header('Location');
        if ($location === null) {
            return null;
        }
        $path = (string) parse_url($location, PHP_URL_PATH);
        $query = parse_url($location, PHP_URL_QUERY);

        return $path . ($query ? '?' . $query : '');
    }

    /**
     * Follow a redirect with a GET, returning the next response.
     */
    public function follow(): self
    {
        $this->assertRedirect();

        return $this->test->get((string) $this->redirectPath());
    }

    public function assertSee(string $text): self
    {
        Assert::assertStringContainsString(e($text), $this->body(), "Expected to see: {$text}");

        return $this;
    }

    public function assertDontSee(string $text): self
    {
        Assert::assertStringNotContainsString(e($text), $this->body(), "Did not expect to see: {$text}");

        return $this;
    }

    /**
     * Assert the raw (unescaped) body contains a string, e.g. HTML markup.
     */
    public function assertSeeRaw(string $text): self
    {
        Assert::assertStringContainsString($text, $this->body());

        return $this;
    }

    /**
     * Assert the raw (unescaped) body does not contain a string, e.g. HTML markup.
     */
    public function assertDontSeeRaw(string $text): self
    {
        Assert::assertStringNotContainsString($text, $this->body());

        return $this;
    }

    public function assertHeader(string $name, ?string $value = null): self
    {
        $actual = $this->response->header($name);
        Assert::assertNotNull($actual, "Missing header {$name}");
        if ($value !== null) {
            Assert::assertSame($value, $actual);
        }

        return $this;
    }

    /**
     * @return array<mixed>
     */
    public function json(): array
    {
        return (array) json_decode($this->body(), true, 512, JSON_THROW_ON_ERROR);
    }
}
