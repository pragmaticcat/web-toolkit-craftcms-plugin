<?php

namespace pragmatic\webtoolkit\tests\unit\domains\seo;

use PHPUnit\Framework\TestCase;
use pragmatic\webtoolkit\domains\seo\services\MarkdownConverter;

/**
 * Tests the HTML to Markdown conversion served to AI agents.
 */
class MarkdownConverterTest extends TestCase
{
    private const PAGE = <<<'HTML'
<!DOCTYPE html>
<html lang="es">
<head>
  <title>Shopify o desarrollo a medida | Studio</title>
  <meta name="description" content="Cuándo elegir cada opción.">
  <link rel="canonical" href="https://example.test/es/blog/shopify">
  <link rel="alternate" hreflang="es" href="https://example.test/es/blog/shopify">
  <link rel="alternate" hreflang="en" href="/en/blog/shopify">
  <link rel="alternate" hreflang="x-default" href="https://example.test/en/blog/shopify">
  <meta property="article:published_time" content="2026-01-02T10:00:00+01:00">
  <meta property="article:modified_time" content="2026-01-05T10:00:00+01:00">
  <meta property="article:author" content="Anna Puig">
  <style>.x{color:red}</style>
  <script>window.track = 1;</script>
</head>
<body>
  <header><nav><a href="/es/">Inicio</a><a href="/es/blog">Blog</a></nav></header>
  <div class="cookie-banner" role="dialog">Aceptar cookies</div>
  <main>
    <article>
      <h1>Shopify o   desarrollo a medida</h1>
      <p class="lead">Una guía <strong>práctica</strong> para <em>decidir</em>.</p>
      <p>Lee <a href="/es/servicios">nuestros servicios</a> o <a href="#top">vuelve arriba</a>.</p>
      <figure>
        <img src="/uploads/tienda.jpg" alt="Tienda online en un portátil">
        <figcaption>Una tienda en Shopify.</figcaption>
      </figure>
      <h2>Ventajas</h2>
      <ul>
        <li>Rápido de lanzar</li>
        <li>Ecosistema de apps
          <ul><li>Pagos</li></ul>
        </li>
      </ul>
      <ol><li>Analiza</li><li>Decide</li></ol>
      <table><tr><th>Opción</th><th>Coste</th></tr><tr><td>Shopify</td><td>Bajo</td></tr></table>
      <pre><code>curl -H "Accept: text/markdown"</code></pre>
      <div hidden>Oculto</div>
      <button>Compartir</button>
    </article>
  </main>
  <footer>© Studio</footer>
</body>
</html>
HTML;

    /** @return void */
    public function testConvertsPageContentAndDropsPageCode(): void
    {
        $result = (new MarkdownConverter())->convert(self::PAGE, 'https://example.test/es/blog/shopify?utm=1');
        $markdown = $result['markdown'];

        self::assertSame('https://example.test/es/blog/shopify', $result['canonical']);
        self::assertSame('es', $result['language']);
        self::assertStringStartsWith("---\ntitle: \"Shopify o desarrollo a medida | Studio\"\nurl: \"https://example.test/es/blog/shopify\"", $markdown);
        self::assertStringContainsString("published: \"2026-01-02T10:00:00+01:00\"\nmodified: \"2026-01-05T10:00:00+01:00\"\nauthor: \"Anna Puig\"\nalternates:\n  \"en\": \"https://example.test/en/blog/shopify\"\n  \"x-default\": \"https://example.test/en/blog/shopify\"\n---", $markdown);
        self::assertSame(['en' => 'https://example.test/en/blog/shopify', 'x-default' => 'https://example.test/en/blog/shopify'], $result['alternates']);
        self::assertStringContainsString("# Shopify o desarrollo a medida\n", $markdown);
        self::assertStringContainsString('Una guía **práctica** para _decidir_.', $markdown);
        self::assertStringContainsString('[nuestros servicios](https://example.test/es/servicios)', $markdown);
        self::assertStringContainsString('o vuelve arriba.', $markdown);
        self::assertStringContainsString('![Tienda online en un portátil](https://example.test/uploads/tienda.jpg)', $markdown);
        self::assertStringContainsString("## Ventajas\n\n- Rápido de lanzar\n- Ecosistema de apps\n  - Pagos", $markdown);
        self::assertStringContainsString("1. Analiza\n2. Decide", $markdown);
        self::assertStringContainsString("| Opción | Coste |\n| --- | --- |\n| Shopify | Bajo |", $markdown);
        self::assertStringContainsString("```\ncurl -H \"Accept: text/markdown\"\n```", $markdown);

        foreach (['window.track', 'color:red', 'Inicio', 'cookies', 'Oculto', 'Compartir', '© Studio'] as $removed) {
            self::assertStringNotContainsString($removed, $markdown);
        }
    }

    /** @return void */
    public function testElementDatesTakePrecedenceOverMetaTags(): void
    {
        $result = (new MarkdownConverter())->convert(self::PAGE, 'https://example.test/es/blog/shopify', [
            'published' => '2025-12-01T00:00:00+00:00',
            'modified' => '2025-12-02T00:00:00+00:00',
        ]);

        self::assertStringContainsString("published: \"2025-12-01T00:00:00+00:00\"\nmodified: \"2025-12-02T00:00:00+00:00\"", $result['markdown']);
    }

    /** @return void */
    public function testWithoutMainElementSkipsHeaderFooterAndCookieBanner(): void
    {
        $html = '<html><body><header>Logo</header><div id="cookie-consent">Cookies</div>'
            . '<section><h2>Hola</h2><p>Texto <a href="contacto">contacto</a></p></section><footer>Pie</footer></body></html>';
        $markdown = (new MarkdownConverter())->convert($html, 'https://example.test/es/sobre/')['markdown'];

        self::assertStringContainsString("## Hola\n\nTexto [contacto](https://example.test/es/sobre/contacto)", $markdown);
        self::assertStringNotContainsString('Logo', $markdown);
        self::assertStringNotContainsString('Cookies', $markdown);
        self::assertStringNotContainsString('Pie', $markdown);
    }
}
