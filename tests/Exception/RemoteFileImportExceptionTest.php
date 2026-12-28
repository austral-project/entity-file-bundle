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

namespace Austral\EntityFileBundle\Tests\Exception;

use Austral\EntityFileBundle\Exception\RemoteFileImportException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Yaml\Yaml;

/**
 * The refusals of the remote import: a key of the domain "austral" translated in English and in French, with the
 * parameters given by RemoteFileImporter.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(RemoteFileImportException::class)]
final class RemoteFileImportExceptionTest extends TestCase
{
  /**
   * Parameters given by RemoteFileImporter, by key.
   */
  private const array PARAMETERS = [
    RemoteFileImportException::INVALID_URL => [],
    RemoteFileImportException::HTTPS_ONLY => [],
    RemoteFileImportException::CREDENTIALS => [],
    RemoteFileImportException::BLOCKED => [],
    RemoteFileImportException::TOO_MANY_REDIRECTS => ['%max%'],
    RemoteFileImportException::UNREACHABLE => [],
    RemoteFileImportException::HTTP_STATUS => ['%status%'],
    RemoteFileImportException::TOO_LARGE => ['%limit%'],
    RemoteFileImportException::EMPTY_FILE => [],
    RemoteFileImportException::SVG => [],
    RemoteFileImportException::MIME_TYPE => ['%mimeType%', '%accepted%'],
    RemoteFileImportException::ALT_REQUIRED => ['%field%'],
    RemoteFileImportException::UNKNOWN_FIELD => ['%field%'],
    RemoteFileImportException::NO_ACCEPTED_TYPE => ['%field%', '%accepted%'],
    RemoteFileImportException::PORT => [],
    RemoteFileImportException::TIMEOUT => ['%seconds%'],
    RemoteFileImportException::NO_TRANSLATION => [],
    RemoteFileImportException::ALT_INVALID => ['%field%', '%max%'],
    RemoteFileImportException::TOO_MANY_PIXELS => ['%width%', '%height%', '%maxPixels%'],
    RemoteFileImportException::INVALID_IMAGE => [],
    RemoteFileImportException::REFUSED_TYPE => ['%mimeType%'],
    RemoteFileImportException::INVALID_FILE => [],
  ];

  public function testEveryKeyIsListed(): void
  {
    $keys = new \ReflectionClass(RemoteFileImportException::class)->getConstants();
    unset($keys['TRANSLATION_DOMAIN']);

    self::assertEqualsCanonicalizing(array_values($keys), array_keys(self::PARAMETERS));
  }

  /**
   * @return iterable<string, array{string, list<string>}>
   */
  public static function keys(): iterable
  {
    foreach (self::PARAMETERS as $key => $parameters)
    {
      yield $key => [$key, $parameters];
    }
  }

  /**
   * A text in every language, with every parameter of the key.
   *
   * @param list<string> $parameters
   */
  #[DataProvider('keys')]
  public function testTheKeyIsTranslatedWithItsParameters(string $key, array $parameters): void
  {
    foreach (['en', 'fr'] as $language)
    {
      $messages = Yaml::parseFile(\dirname(__DIR__, 2)."/translations/austral.{$language}.yaml");
      self::assertIsArray($messages);
      $text = $messages;
      foreach (explode('.', $key) as $part)
      {
        self::assertIsArray($text, "{$key} in austral.{$language}");
        $text = $text[$part] ?? null;
      }
      self::assertIsString($text, "{$key} in austral.{$language}");
      self::assertNotSame('', trim($text));
      foreach ($parameters as $parameter)
      {
        self::assertStringContainsString($parameter, $text, "{$key} in austral.{$language}");
      }
    }
  }

  public function testTheMessageIsTranslatedWithItsParameters(): void
  {
    $exception = new RemoteFileImportException(RemoteFileImportException::HTTP_STATUS, ['%status%' => '404']);

    self::assertSame('austral', $exception->getTranslationDomain());
    self::assertSame("L'adresse a répondu avec le statut HTTP 404.", $exception->trans($this->translator('fr')));
    self::assertSame('The address answered with the HTTP status 404.', $exception->trans($this->translator('fr'), 'en'));
  }

  /**
   * The message of the exception is the key: the internal cause stays in the previous exception.
   */
  public function testTheMessageHoldsNoInternalDetail(): void
  {
    $cause = new \RuntimeException('Host "intranet.local" is blocked for "https://intranet.local/a.png".');
    $exception = new RemoteFileImportException(RemoteFileImportException::BLOCKED, [], $cause);

    self::assertSame(RemoteFileImportException::BLOCKED, $exception->getMessage());
    self::assertSame([], $exception->getMessageParameters());
    self::assertSame($cause, $exception->getPrevious());
  }

  /**
   * @param string $language
   *
   * @return Translator
   */
  private function translator(string $language): Translator
  {
    $translator = new Translator($language);
    $translator->addLoader('yaml', new YamlFileLoader());
    foreach (['en', 'fr'] as $locale)
    {
      $translator->addResource('yaml', \dirname(__DIR__, 2)."/translations/austral.{$locale}.yaml", $locale, 'austral');
    }

    return $translator;
  }
}
