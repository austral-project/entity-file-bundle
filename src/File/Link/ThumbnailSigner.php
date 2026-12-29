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

namespace Austral\EntityFileBundle\File\Link;

/**
 * Austral Thumbnail Signer.
 *
 * Signs the addresses of the thumbnails: parameter "sig", an HMAC-SHA256 of the path with kernel.secret
 * (32 hexadecimal characters). FileController renders a new thumbnail only for a signed address, so that a visitor
 * cannot ask for any size. The host and the other parameters ("v") are not signed. The path is decoded first: the
 * signature does not depend on its encoding.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 *
 * @final
 */
class ThumbnailSigner
{
  /**
   * Query parameter of the signature.
   */
  public const string PARAMETER = 'sig';

  /**
   * Length of the signature (hexadecimal characters).
   */
  public const int SIGNATURE_LENGTH = 32;

  /**
   * ThumbnailSigner constructor
   *
   * @param string|null $secret kernel.secret, refused when it is used if it is null or empty
   */
  public function __construct(#[\SensitiveParameter] private readonly ?string $secret)
  {
  }

  /**
   * sign
   * The address with its signature, which replaces the one already there. The other parameters and the fragment are
   * kept.
   *
   * @param string      $url        address to complete
   * @param string|null $requestUrl address asked by the browser, whose path is signed: needed only when $url is relative
   *                                to the current page
   *
   * @return string
   */
  public function sign(string $url, ?string $requestUrl = null): string
  {
    [$address, $fragment] = explode('#', $url, 2) + [1 => null];
    [$path, $query] = explode('?', $address, 2) + [1 => ''];

    $parameters = array_filter(
      explode('&', $query),
      static fn (string $parameter): bool => '' !== $parameter && self::PARAMETER !== urldecode(explode('=', $parameter, 2)[0])
    );
    $parameters[] = self::PARAMETER.'='.$this->signature($this->path($requestUrl ?? $url));

    return $path.'?'.implode('&', $parameters).(null !== $fragment ? "#{$fragment}" : '');
  }

  /**
   * verify
   * Whether the signature is the one of the path.
   *
   * @param string      $path      path of the request, with its base URL and without its parameters
   * @param string|null $signature
   *
   * @return bool
   */
  public function verify(string $path, ?string $signature): bool
  {
    return null !== $signature && '' !== $signature && hash_equals($this->signature($path), $signature);
  }

  /**
   * path
   * Path of an address, without its scheme, its host, its parameters and its fragment.
   *
   * @param string $url
   *
   * @return string
   */
  private function path(string $url): string
  {
    return (string) preg_replace('~^(?:[a-z][a-z0-9+.-]*:)?//[^/]*~i', '', substr($url, 0, strcspn($url, '?#')));
  }

  /**
   * signature
   *
   * @param string $path
   *
   * @return string
   *
   * @throws \InvalidArgumentException when kernel.secret is null or empty: anyone could compute the signature
   */
  private function signature(string $path): string
  {
    if (null === $this->secret || '' === $this->secret)
    {
      throw new \InvalidArgumentException('EntityFileBundle -> ThumbnailSigner : A non-empty secret (kernel.secret) is required to sign the thumbnails');
    }

    return substr(hash_hmac('sha256', 'austral_entity_file.thumbnail|'.rawurldecode($path), $this->secret), 0, self::SIGNATURE_LENGTH);
  }
}
