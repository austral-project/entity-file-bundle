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

namespace Austral\EntityFileBundle\Tests;

use Austral\EntityFileBundle\Validator\SvgSecurity;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The messages of the constraints (domain validators): the same keys in English and in French, the keys used by the
 * code present.
 */
#[CoversNothing]
final class TranslationsTest extends TestCase
{
  private const string TRANSLATIONS = __DIR__.'/../translations';

  /**
   * The same keys in the files of every language.
   *
   * @return void
   */
  public function testTheSameKeysInEveryLanguage(): void
  {
    self::assertSame(array_keys($this->messages('en')), array_keys($this->messages('fr')));
  }

  /**
   * The keys given to the constraints, the violations and the form errors of src/.
   *
   * @return iterable<string, array{string}>
   */
  public static function usedKeys(): iterable
  {
    foreach ([
      'file.errors.maxSize',
      'file.errors.mimeTypes',
      'file.errors.required',
      'file.errors.tooManyPixels',
      new SvgSecurity()->message,
      new SvgSecurity()->unreadableMessage,
      new SvgSecurity()->externalResourceMessage,
    ] as $key)
    {
      yield $key => [$key];
    }
  }

  /**
   * A key used by the code has a text in every language.
   *
   * @param string $key
   *
   * @return void
   */
  #[DataProvider('usedKeys')]
  public function testTheKeysUsedByTheCode(string $key): void
  {
    foreach (['en', 'fr'] as $language)
    {
      self::assertNotSame('', trim($this->messages($language)[$key] ?? ''), "{$key} in validators.{$language}");
    }
  }

  /**
   * The parameters given by the code are in the text.
   *
   * @return iterable<string, array{string, list<string>}>
   */
  public static function parameters(): iterable
  {
    yield 'file.errors.maxSize' => ['file.errors.maxSize', ['{{ size }}', '{{ limit }}', '{{ suffix }}']];
    yield 'file.errors.tooManyPixels' => ['file.errors.tooManyPixels', ['{{ width }}', '{{ height }}', '{{ max_pixels }}']];
  }

  /**
   * A parameter lost in a translation would hide the value from the visitor.
   *
   * @param string       $key
   * @param list<string> $parameters
   *
   * @return void
   */
  #[DataProvider('parameters')]
  public function testTheParametersAreInEveryLanguage(string $key, array $parameters): void
  {
    foreach (['en', 'fr'] as $language)
    {
      foreach ($parameters as $parameter)
      {
        self::assertStringContainsString($parameter, $this->messages($language)[$key] ?? '', "{$key} in validators.{$language}");
      }
    }
  }

  /**
   * The messages of a language by key, sorted by key.
   *
   * @param string $language
   *
   * @return array<string, string>
   */
  private function messages(string $language): array
  {
    $file = self::TRANSLATIONS."/validators.{$language}.yaml";
    self::assertFileExists($file);
    $values = Yaml::parseFile($file);
    self::assertIsArray($values);
    $messages = $this->flatten($values);
    ksort($messages);

    return $messages;
  }

  /**
   * The keys in a tree, never flat keys (the messages of SvgSecurity are sentences, not keys).
   *
   * @param array<mixed> $values
   * @param string       $prefix
   *
   * @return array<string, string>
   */
  private function flatten(array $values, string $prefix = ''): array
  {
    $messages = [];
    foreach ($values as $key => $value)
    {
      if (!str_contains((string) $key, ' '))
      {
        self::assertStringNotContainsString('.', (string) $key, "A flat key: {$prefix}{$key}.");
      }
      if (\is_array($value))
      {
        $messages = [...$messages, ...$this->flatten($value, "{$prefix}{$key}.")];
      }
      else
      {
        self::assertIsString($value, "{$prefix}{$key}");
        $messages["{$prefix}{$key}"] = $value;
      }
    }

    return $messages;
  }
}
