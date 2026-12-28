<?php

/*
 * This file is part of the Austral EntityFile Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Austral\EntityFileBundle\Tests\Validator;

use Austral\EntityFileBundle\Validator\SvgSecurity;
use Austral\EntityFileBundle\Validator\SvgSecurityValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * The files of the usual editors are accepted, the ones that contain code or load an external resource are refused, whatever the way it is written.
 *
 * @extends ConstraintValidatorTestCase<SvgSecurityValidator>
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(SvgSecurityValidator::class)]
final class SvgSecurityValidatorTest extends ConstraintValidatorTestCase
{
  /**
   * Opening tag with the namespaces of the drawings.
   */
  private const string SVG = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10">';

  /**
   * @var string
   */
  private string $folder;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void
  {
    parent::setUp();
    $this->folder = sys_get_temp_dir().'/austral-entity-file-svg-'.bin2hex(random_bytes(6));
    mkdir($this->folder, 0o777, true);
  }

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void
  {
    $filesystem = new Filesystem();
    $filesystem->remove($this->folder);
    parent::tearDown();
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function safeFiles(): iterable
  {
    yield 'self-closing elements' => [self::SVG.'<path d="M0 0h10v10z"/><circle cx="5" cy="5" r="4" /></svg>'];
    yield 'XML declaration' => ['<?xml version="1.0" encoding="UTF-8" standalone="no"?>'."\n".self::SVG.'<rect width="10" height="10"/></svg>'];
    yield 'Illustrator' => ['<?xml version="1.0" encoding="utf-8"?><!-- Generator: Adobe Illustrator 27.0 --><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">'.self::SVG.'<g id="Layer_1"><path d="M0 0"/></g></svg>'];
    yield 'ellipse, title and text' => [self::SVG.'<title>Once upon a script: on/off</title><desc>A logo</desc><ellipse cx="5" cy="5" rx="4" ry="2"/><text font-size="12" font-family="Arial">expression</text></svg>'];
    yield 'gradients' => [self::SVG.'<defs><linearGradient id="a"><stop offset="0" stop-color="#fff"/></linearGradient><radialGradient id="b" xlink:href="#a"/></defs><rect fill="url(#a)" width="10" height="10"/></svg>'];
    yield 'style element and attribute' => [self::SVG.'<style type="text/css"><![CDATA[.a{fill:#f00;stroke:url(#a)}]]></style><path class="a" style="fill:none;stroke-width:2" d="M0 0"/></svg>'];
    yield 'use of a symbol' => [self::SVG.'<symbol id="icon"><path d="M0 0"/></symbol><use href="#icon"/><use xlink:href="#icon"/></svg>'];
    yield 'Inkscape' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" xmlns:sodipodi="http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd" xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:cc="http://creativecommons.org/ns#" inkscape:version="1.3"><sodipodi:namedview inkscape:zoom="1"><inkscape:grid type="xygrid"/></sodipodi:namedview><metadata><rdf:RDF><cc:Work rdf:about=""/></rdf:RDF></metadata><g inkscape:label="Layer 1" inkscape:groupmode="layer"/></svg>'];
    yield 'prefixed root' => ['<svg:svg xmlns:svg="http://www.w3.org/2000/svg"><svg:path d="M0 0"/></svg:svg>'];
    yield 'web link' => [self::SVG.'<a href="https://austral.dev/?a=1:2"><path d="M0 0"/></a></svg>'];
    yield 'relative link' => [self::SVG.'<a href="../page.html#a:b"><path d="M0 0"/></a></svg>'];
    foreach (['png', 'jpeg', 'jpg', 'gif', 'webp'] as $format)
    {
      yield "embedded {$format}" => [self::SVG."<image width=\"1\" height=\"1\" xlink:href=\"data:image/{$format};base64,AAAA\"/></svg>"];
    }
    yield 'embedded font and image in a style' => [self::SVG.'<style>@font-face{font-family:a;src:url("data:font/woff2;base64,AAAA")}.a{background:url(data:image/png;base64,AAAA)}</style></svg>'];
    yield 'anchors in the attributes' => [self::SVG.'<g fill="url(#a)" stroke="url( \'#b\' )" clip-path="url(&quot;#c&quot;)" filter="url(#d) blur(2px)" mask="none"/></svg>'];
    yield 'anchors in the animations' => [self::SVG.'<rect><animate attributeName="fill" values="url(#a);url(#b)" dur="1s"/><animateMotion><mpath href="#path"/></animateMotion></rect></svg>'];
    yield 'empty links' => [self::SVG.'<image href=""/><path fill="url()" stroke="url(\'\')"/></svg>'];
    yield 'text that looks like an address' => [self::SVG.'<text aria-label="Page (https://austral.dev)">https://austral.dev/logo.png</text></svg>'];
    yield 'animation of a drawing' => [self::SVG.'<circle r="1"><animate attributeName="r" from="1" to="5" values="1;5;1" dur="1s"/><animateTransform attributeName="transform" type="rotate" from="0" to="360" dur="1s"/></circle></svg>'];
    yield 'UTF-16' => [self::utf16(self::SVG.'<path d="M0 0"/></svg>')];
  }

  /**
   * @param string $content
   *
   * @return void
   */
  #[DataProvider('safeFiles')]
  public function testAUsualFileIsAccepted(string $content): void
  {
    $this->validator->validate($this->file($content), new SvgSecurity());

    $this->assertNoViolation();
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function dangerousFiles(): iterable
  {
    foreach (['script', 'foreignObject', 'iframe', 'embed', 'object', 'handler', 'listener', 'audio', 'video'] as $element)
    {
      yield "element {$element}" => [self::SVG."<{$element}/></svg>"];
    }
    yield 'upper case element' => [self::SVG.'<SCRIPT>alert(1)</SCRIPT></svg>'];
    yield 'prefixed element' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script></svg>'];
    yield 'XHTML element' => [self::SVG.'<img xmlns="http://www.w3.org/1999/xhtml" src="logo.png"/></svg>'];
    yield 'prefixed XHTML element' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:h="http://www.w3.org/1999/xhtml"><g><h:form action="https://example.com"/></g></svg>'];

    yield 'event on the root' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'];
    yield 'event on an element, upper case' => [self::SVG.'<path d="M0 0" onClick="alert(1)"/></svg>'];

    yield 'javascript link' => [self::SVG.'<a href="javascript:alert(1)"/></svg>'];
    yield 'javascript xlink' => [self::SVG.'<a xlink:href="JavaScript:alert(1)"/></svg>'];
    yield 'javascript link cut by a new line' => [self::SVG.'<a href="java&#10;script:alert(1)"/></svg>'];
    yield 'javascript link after spaces' => [self::SVG.'<a href=" &#9; javascript:alert(1)"/></svg>'];
    yield 'javascript link in character references' => [self::SVG.'<a href="&#106;&#x61;vascript&#58;alert(1)"/></svg>'];
    yield 'vbscript link' => [self::SVG.'<a href="vbscript:alert(1)"/></svg>'];
    yield 'javascript source' => [self::SVG.'<image src="javascript:alert(1)"/></svg>'];
    yield 'embedded HTML' => [self::SVG.'<a href="data:text/html;base64,AAAA"/></svg>'];
    yield 'embedded SVG' => [self::SVG.'<use href="data:image/svg+xml;base64,AAAA#a"/></svg>'];

    yield 'animation of a link' => [self::SVG.'<a><animate attributeName="href" to="#a"/></a></svg>'];
    yield 'animation of an xlink' => [self::SVG.'<a><set attributeName="xlink:href" to="#a"/></a></svg>'];
    yield 'animation of an event' => [self::SVG.'<set attributeName="onmouseover" to="alert(1)"/></svg>'];
    foreach (['to', 'from', 'values'] as $attribute)
    {
      yield "javascript in {$attribute}" => [self::SVG."<animate attributeName=\"x\" {$attribute}=\"javascript:alert(1)\"/></svg>"];
    }

    foreach (['url(javascript:alert(1))', 'expression(alert(1))', '@import "a.css";'] as $style)
    {
      yield "style element: {$style}" => [self::SVG."<style>{$style}</style></svg>"];
      yield "style attribute: {$style}" => [self::SVG.'<path style="'.htmlspecialchars($style).'"/></svg>'];
    }
    yield 'style in CSS escapes' => [self::SVG.'<style>@\69mport "a.css";</style></svg>'];

    yield 'entity' => ['<!DOCTYPE svg [<!ENTITY a "b">]>'.self::SVG.'<text>&a;</text></svg>'];
    yield 'external entity' => ['<!DOCTYPE svg [<!ENTITY a SYSTEM "file:///etc/passwd">]>'.self::SVG.'<text>&a;</text></svg>'];
    yield 'default value of an attribute' => ['<!DOCTYPE svg [<!ATTLIST svg onload CDATA "alert(1)">]>'.self::SVG.'</svg>'];
    yield 'entity known by the browser only' => ['<!DOCTYPE svg PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd">'.self::SVG.'<a href="javascript&colon;alert(1)"/></svg>'];
    yield 'style sheet instruction' => ['<?xml-stylesheet type="text/xsl" href="a.xsl"?>'.self::SVG.'</svg>'];
    yield 'other root' => ['<html xmlns="http://www.w3.org/1999/xhtml"><body/></html>'];
    yield 'UTF-16' => [self::utf16(self::SVG.'<script>alert(1)</script></svg>')];
  }

  /**
   * @param string $content
   *
   * @return void
   */
  #[DataProvider('dangerousFiles')]
  public function testAFileWithCodeIsRefused(string $content): void
  {
    $constraint = new SvgSecurity();

    $this->validator->validate($this->file($content), $constraint);

    $this->buildViolation($constraint->message)->assertRaised();
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function externalFiles(): iterable
  {
    foreach (['image', 'use', 'feImage', 'linearGradient', 'pattern', 'textPath', 'mpath'] as $element)
    {
      yield "element {$element}" => [self::SVG."<{$element} href=\"https://example.com/a.svg#a\"/></svg>"];
    }
    yield 'xlink' => [self::SVG.'<image xlink:href="http://example.com/a.png"/></svg>'];
    yield 'without protocol' => [self::SVG.'<image href="//example.com/a.png"/></svg>'];
    yield 'relative path' => [self::SVG.'<image href="/logout"/></svg>'];
    yield 'image in a link' => [self::SVG.'<a href="https://austral.dev"><image href="https://example.com/a.png"/></a></svg>'];
    yield 'address after spaces' => [self::SVG.'<image href=" &#10; https://example.com/a.png"/></svg>'];

    foreach (['url(https://example.com/a.png)', 'url( "https://example.com/a.png" )', "URL('//example.com/a.png')", 'url(a.png)', '\75rl(https://example.com/a.png)', 'url(#a) url(https://example.com/a.png)', 'image-set("https://example.com/a.png" 1x)'] as $value)
    {
      yield "style element: {$value}" => [self::SVG."<style>.a{fill:{$value}}</style></svg>"];
      yield "style attribute: {$value}" => [self::SVG.'<path style="fill:'.htmlspecialchars($value).'"/></svg>'];
      yield "attribute: {$value}" => [self::SVG.'<path fill="'.htmlspecialchars($value).'"/></svg>'];
    }
    yield 'font' => [self::SVG.'<style>@font-face{font-family:a;src:url(https://example.com/a.woff2)}</style></svg>'];
    foreach (['to', 'from', 'values'] as $attribute)
    {
      yield "animation, {$attribute}" => [self::SVG."<animate attributeName=\"fill\" {$attribute}=\"url(https://example.com/a.svg#a)\"/></svg>"];
    }
  }

  /**
   * @param string $content
   *
   * @return void
   */
  #[DataProvider('externalFiles')]
  public function testAFileThatLoadsAnExternalResourceIsRefused(string $content): void
  {
    $constraint = new SvgSecurity();

    $this->validator->validate($this->file($content), $constraint);

    $this->buildViolation($constraint->externalResourceMessage)->assertRaised();
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function unreadableFiles(): iterable
  {
    yield 'empty' => [''];
    yield 'not XML' => ['a text'];
    yield 'element not closed' => [self::SVG.'<path d="M0 0">'];
  }

  /**
   * @param string $content
   *
   * @return void
   */
  #[DataProvider('unreadableFiles')]
  public function testAnUnreadableFileIsRefused(string $content): void
  {
    $constraint = new SvgSecurity();

    $this->validator->validate($this->file($content), $constraint);

    $this->buildViolation($constraint->unreadableMessage)->assertRaised();
  }

  /**
   * The MIME type is read in the content: another extension does not avoid the check.
   *
   * @return void
   */
  public function testAnSvgWithAnotherExtensionIsChecked(): void
  {
    $constraint = new SvgSecurity();

    $this->validator->validate($this->file('<?xml version="1.0"?>'.self::SVG.'<script>alert(1)</script></svg>', 'logo.png'), $constraint);

    $this->buildViolation($constraint->message)->assertRaised();
  }

  /**
   * @return void
   */
  public function testAnotherFileIsNotChecked(): void
  {
    $this->validator->validate($this->file('A text about <script>', 'notes.txt'), new SvgSecurity());
    $this->validator->validate(null, new SvgSecurity());

    $this->assertNoViolation();
  }

  /**
   * @return void
   */
  public function testTheErrorsOfLibxmlAreRestored(): void
  {
    $previous = libxml_use_internal_errors(false);
    try
    {
      $this->validator->validate($this->file('<svg'), new SvgSecurity());

      self::assertFalse(libxml_use_internal_errors(false));
      self::assertSame([], libxml_get_errors());
    }
    finally
    {
      libxml_use_internal_errors($previous);
    }
  }

  /**
   * @return void
   */
  public function testAnotherConstraintIsRefused(): void
  {
    $this->expectException(UnexpectedTypeException::class);

    $this->validator->validate(null, new NotBlank());
  }

  /**
   * {@inheritDoc}
   */
  protected function createValidator(): SvgSecurityValidator
  {
    return new SvgSecurityValidator();
  }

  /**
   * The text in UTF-16 with its byte order mark: no tag is readable in the source.
   *
   * @param string $content
   *
   * @return string
   */
  private static function utf16(string $content): string
  {
    return "\xFF\xFE".mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>'.$content, 'UTF-16LE', 'UTF-8');
  }

  /**
   * @param string $content
   * @param string $name
   *
   * @return UploadedFile
   */
  private function file(string $content, string $name = 'logo.svg'): UploadedFile
  {
    file_put_contents("{$this->folder}/upload", $content);

    return new UploadedFile("{$this->folder}/upload", $name, test: true);
  }
}
