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

namespace Austral\EntityFileBundle\Exception;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Refusal of the import of a remote file (RemoteFileImporter): a translation key of the domain "austral" and its
 * parameters, safe to show to the user or to an AI client. It never holds an internal detail (resolved address,
 * trace); the previous exception, when there is one, is for the logs only.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class RemoteFileImportException extends \RuntimeException implements TranslatableInterface
{
  /**
   * Translation domain of the keys.
   */
  public const string TRANSLATION_DOMAIN = 'austral';

  public const string INVALID_URL = 'file.import.errors.invalidUrl';

  public const string HTTPS_ONLY = 'file.import.errors.httpsOnly';

  public const string CREDENTIALS = 'file.import.errors.credentials';

  public const string BLOCKED = 'file.import.errors.blocked';

  public const string TOO_MANY_REDIRECTS = 'file.import.errors.tooManyRedirects';

  public const string UNREACHABLE = 'file.import.errors.unreachable';

  public const string HTTP_STATUS = 'file.import.errors.httpStatus';

  public const string TOO_LARGE = 'file.import.errors.tooLarge';

  public const string EMPTY_FILE = 'file.import.errors.empty';

  public const string SVG = 'file.import.errors.svg';

  public const string MIME_TYPE = 'file.import.errors.mimeType';

  public const string ALT_REQUIRED = 'file.import.errors.altRequired';

  public const string UNKNOWN_FIELD = 'file.import.errors.unknownField';

  public const string NO_ACCEPTED_TYPE = 'file.import.errors.noAcceptedType';

  public const string PORT = 'file.import.errors.port';

  public const string TIMEOUT = 'file.import.errors.timeout';

  public const string NO_TRANSLATION = 'file.import.errors.noTranslation';

  public const string ALT_INVALID = 'file.import.errors.altInvalid';

  public const string TOO_MANY_PIXELS = 'file.import.errors.tooManyPixels';

  public const string INVALID_IMAGE = 'file.import.errors.invalidImage';

  public const string REFUSED_TYPE = 'file.import.errors.refusedType';

  public const string INVALID_FILE = 'file.import.errors.invalidFile';

  /**
   * @param string                $messageKey        Translation key (one of the constants of this class)
   * @param array<string, string> $messageParameters Parameters of the message (%name% => value)
   * @param \Throwable|null       $previous          Internal cause, for the logs only
   */
  public function __construct(
    private readonly string $messageKey,
    private readonly array $messageParameters = [],
    ?\Throwable $previous = null,
  ) {
    parent::__construct(strtr($messageKey, $messageParameters), 0, $previous);
  }

  /**
   * getMessageKey
   *
   * @return string
   */
  public function getMessageKey(): string
  {
    return $this->messageKey;
  }

  /**
   * getMessageParameters
   *
   * @return array<string, string>
   */
  public function getMessageParameters(): array
  {
    return $this->messageParameters;
  }

  /**
   * getTranslationDomain
   *
   * @return string
   */
  public function getTranslationDomain(): string
  {
    return self::TRANSLATION_DOMAIN;
  }

  /**
   * The message in the language asked for (domain "austral").
   *
   * @param TranslatorInterface $translator
   * @param string|null         $locale
   *
   * @return string
   */
  public function trans(TranslatorInterface $translator, ?string $locale = null): string
  {
    return $translator->trans($this->messageKey, $this->messageParameters, self::TRANSLATION_DOMAIN, $locale);
  }
}
