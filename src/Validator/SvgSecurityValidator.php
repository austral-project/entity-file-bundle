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

namespace Austral\EntityFileBundle\Validator;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Refuses an SVG file that contains code: the file is parsed as XML and the document is checked, not its source
 * (encoding, prefixes and character references are resolved by the parser).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
class SvgSecurityValidator extends ConstraintValidator
{
  /**
   * Namespace of the HTML elements, all refused: a form, a base or a meta refresh runs in an SVG file too.
   */
  private const string HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

  /**
   * Refused elements (local names in lower case).
   */
  private const array FORBIDDEN_ELEMENTS = ['script', 'foreignobject', 'iframe', 'embed', 'object', 'handler', 'listener', 'audio', 'video'];

  /**
   * Elements that change an attribute of another element (local names in lower case).
   */
  private const array ANIMATION_ELEMENTS = ['animate', 'animatecolor', 'animatemotion', 'animatetransform', 'set'];

  /**
   * libxml errors of an undefined entity (XML_ERR_UNDECLARED_ENTITY, XML_WAR_UNDECLARED_ENTITY).
   */
  private const array UNDEFINED_ENTITY_ERRORS = [26, 27];

  /**
   * {@inheritDoc}
   *
   * @throws UnexpectedTypeException when the constraint is not SvgSecurity
   */
  public function validate(mixed $value, Constraint $constraint): void
  {
    if (!$constraint instanceof SvgSecurity)
    {
      throw new UnexpectedTypeException($constraint, SvgSecurity::class);
    }

    // No file or invalid file: let the File constraint handle it
    if (!$value instanceof UploadedFile || !$value->isValid())
    {
      return;
    }

    // Only check the content of SVG files
    $mimeType = $value->getMimeType();
    $extension = strtolower($value->getClientOriginalExtension());

    if ('image/svg+xml' === $mimeType || 'image/svg' === $mimeType || 'svg' === $extension)
    {
      $content = file_get_contents($value->getPathname());

      if (false === $content)
      {
        $this->context->buildViolation($constraint->unreadableMessage)->addViolation();

        return;
      }

      $document = new \DOMDocument();
      $undefinedEntity = false;
      if (!$this->load($document, $content, $undefinedEntity))
      {
        $this->context->buildViolation($constraint->unreadableMessage)->addViolation();

        return;
      }

      if ($undefinedEntity || $this->hasDangerousCode($document))
      {
        $this->context->buildViolation($constraint->message)->addViolation();
      }
    }
  }

  /**
   * Parses the file without network access, external DTD nor replacement of the entities.
   *
   * @param \DOMDocument $document
   * @param string       $content
   * @param bool         $undefinedEntity Set to true when the file uses an entity that it does not define: the parser
   *                                      drops it, a browser can know it (javascript&colon;) from the DOCTYPE
   *
   * @return bool false when the file is empty or is not XML
   */
  private function load(\DOMDocument $document, string $content, bool &$undefinedEntity): bool
  {
    if ('' === $content)
    {
      return false;
    }

    $previousErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();
    try
    {
      $loaded = $document->loadXML($content, LIBXML_NONET);
      foreach (libxml_get_errors() as $error)
      {
        $undefinedEntity = $undefinedEntity || \in_array($error->code, self::UNDEFINED_ENTITY_ERRORS, true);
      }

      return $loaded && null !== $document->documentElement;
    }
    finally
    {
      libxml_clear_errors();
      libxml_use_internal_errors($previousErrors);
    }
  }

  /**
   * @param \DOMDocument $document
   *
   * @return bool
   */
  private function hasDangerousCode(\DOMDocument $document): bool
  {
    if (!$document->documentElement || 'svg' !== $this->localName($document->documentElement))
    {
      return true;
    }

    // entities, and default values of attributes (<!ATTLIST svg onload CDATA "...">) that a browser adds to the elements
    if ($document->doctype && preg_match('/<!(ENTITY|ATTLIST)|<\?xml-stylesheet/i', (string) $document->doctype->internalSubset))
    {
      return true;
    }

    foreach (new \DOMXPath($document)->query('//processing-instruction()') ?: [] as $instruction)
    {
      if ('xml-stylesheet' === strtolower($instruction->nodeName))
      {
        return true;
      }
    }

    foreach ($document->getElementsByTagName('*') as $element)
    {
      if ($this->isDangerousElement($element))
      {
        return true;
      }
    }

    return false;
  }

  /**
   * @param \DOMElement $element
   *
   * @return bool
   */
  private function isDangerousElement(\DOMElement $element): bool
  {
    $elementName = $this->localName($element);
    if (self::HTML_NAMESPACE === $element->namespaceURI || \in_array($elementName, self::FORBIDDEN_ELEMENTS, true))
    {
      return true;
    }
    if ('style' === $elementName && $this->isDangerousStyle($element->textContent))
    {
      return true;
    }

    /** @var \DOMAttr $attribute */
    foreach ($element->attributes as $attribute)
    {
      $name = $this->localName($attribute);
      $value = $attribute->value;
      $dangerous = match (true)
      {
        str_starts_with($name, 'on') => true,
        'href' === $name, 'src' === $name => !$this->isAllowedUrl($value),
        'style' === $name => $this->isDangerousStyle($value),
        'attributename' === $name => \in_array($elementName, self::ANIMATION_ELEMENTS, true) && $this->isDangerousAnimation($value),
        'to' === $name, 'from' === $name, 'values' === $name => str_contains($this->normalize($value), 'javascript:'),
        default => false,
      };
      if ($dangerous)
      {
        return true;
      }
    }

    return false;
  }

  /**
   * Whether a link is an anchor, an http(s) URL, a relative path or an embedded bitmap image.
   *
   * @param string $url
   *
   * @return bool
   */
  private function isAllowedUrl(string $url): bool
  {
    $url = $this->normalize($url);

    return 1 === preg_match('#^(https?://|data:image/(png|jpe?g|gif|webp)[;,])#', $url) || 1 !== preg_match('#^[^/?\#:]*+:#', $url);
  }

  /**
   * Whether an animation changes a link or an event handler.
   *
   * @param string $attributeName Value of the attributeName attribute
   *
   * @return bool
   */
  private function isDangerousAnimation(string $attributeName): bool
  {
    $attributeName = $this->withoutPrefix($this->normalize($attributeName));

    return 'href' === $attributeName || str_starts_with($attributeName, 'on');
  }

  /**
   * Whether a style contains JavaScript or imports another style sheet, CSS escapes (\69) decoded.
   *
   * @param string $style
   *
   * @return bool
   */
  private function isDangerousStyle(string $style): bool
  {
    $style = preg_replace_callback(
      '/\\\\(?:([0-9a-f]{1,6})\s?|([^\r\n]))/i',
      static fn (array $matches): string => '' !== $matches[1] ? (string) mb_chr((int) hexdec($matches[1]), 'UTF-8') : $matches[2],
      $style
    ) ?? $style;

    return 1 === preg_match('/javascript:|expression\(|@import/', $this->normalize($style));
  }

  /**
   * Lower case value without white space, control nor invisible characters, which a browser ignores in a URL.
   *
   * @param string $value
   *
   * @return string
   */
  private function normalize(string $value): string
  {
    return strtolower(preg_replace('/[\p{C}\p{Z}\s]+/u', '', $value) ?? $value);
  }

  /**
   * Name of an element or of an attribute without its prefix, in lower case.
   *
   * @param \DOMNode $node
   *
   * @return string
   */
  private function localName(\DOMNode $node): string
  {
    return $this->withoutPrefix(strtolower($node->nodeName));
  }

  /**
   * @param string $name
   *
   * @return string
   */
  private function withoutPrefix(string $name): string
  {
    $position = strrpos($name, ':');

    return false === $position ? $name : substr($name, $position + 1);
  }
}
