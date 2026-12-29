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

namespace Austral\EntityFileBundle\Tests\File\Link;

use Austral\EntityFileBundle\File\Link\ThumbnailSigner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Signature of the path of an address: independent of the host, of the other parameters and of the encoding, changed by
 * any other path or secret.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(ThumbnailSigner::class)]
final class ThumbnailSignerTest extends TestCase
{
  private const string PATH = '/thumbnail/picture/42/image/original/resize-ratio/300x200/photo.png';

  /**
   * Address, then the signed address ("SIG" is the signature of self::PATH).
   *
   * @return iterable<string, array{string, string}>
   */
  public static function addresses(): iterable
  {
    yield 'path' => [self::PATH, self::PATH.'?sig=SIG'];
    yield 'other parameters' => [self::PATH.'?v=2f15a9ba&force=1', self::PATH.'?v=2f15a9ba&force=1&sig=SIG'];
    yield 'encoded parameters' => [self::PATH.'?a=b%26c&d[]=1&d[]=2&e', self::PATH.'?a=b%26c&d[]=1&d[]=2&e&sig=SIG'];
    yield 'fragment' => [self::PATH.'#top', self::PATH.'?sig=SIG#top'];
    yield 'fragment with a question mark and a hash' => [self::PATH.'?v=1#a?b#c', self::PATH.'?v=1&sig=SIG#a?b#c'];
    yield 'empty query' => [self::PATH.'?', self::PATH.'?sig=SIG'];
    yield 'wrong signature replaced' => [self::PATH.'?sig=wrong&v=1', self::PATH.'?v=1&sig=SIG'];
    yield 'several signatures replaced' => [self::PATH.'?sig=a&v=1&sig=b&%73ig=c&sig', self::PATH.'?v=1&sig=SIG'];
    yield 'other parameter that ends with sig' => [self::PATH.'?xsig=1&sigx=2', self::PATH.'?xsig=1&sigx=2&sig=SIG'];
    yield 'absolute' => ['https://www.austral.test'.self::PATH.'?v=1', 'https://www.austral.test'.self::PATH.'?v=1&sig=SIG'];
    yield 'absolute with a port' => ['http://www.austral.test:8080'.self::PATH, 'http://www.austral.test:8080'.self::PATH.'?sig=SIG'];
    yield 'without scheme' => ['//www.austral.test'.self::PATH, '//www.austral.test'.self::PATH.'?sig=SIG'];
  }

  /**
   * @param string $url
   * @param string $signedUrl
   *
   * @return void
   */
  #[DataProvider('addresses')]
  public function testTheAddressIsSigned(string $url, string $signedUrl): void
  {
    $signer = $this->signer();
    $signature = $this->signature(self::PATH);

    self::assertSame(str_replace('SIG', $signature, $signedUrl), $signer->sign($url));
    self::assertSame($signer->sign($url), $signer->sign($signer->sign($url)), 'Signed twice: the same address.');
    self::assertTrue($signer->verify(self::PATH, $signature));
  }

  /**
   * The formula: a change invalidates every address already in a cache.
   *
   * @return void
   */
  public function testTheSignatureIsATruncatedHmacOfThePath(): void
  {
    self::assertMatchesRegularExpression('/^[0-9a-f]{32}\z/', $this->signature(self::PATH));
    self::assertSame(substr(hash_hmac('sha256', 'austral_entity_file.thumbnail|'.self::PATH, 'test-secret'), 0, 32), $this->signature(self::PATH));
  }

  /**
   * @return void
   */
  public function testTheAddressRelativeToThePageIsSignedWithItsPath(): void
  {
    self::assertSame('../thumbnail/photo.png?v=1&sig='.$this->signature('/site/thumbnail/photo.png'), $this->signer()->sign('../thumbnail/photo.png?v=1', 'https://www.austral.test/site/thumbnail/photo.png?v=2'));
  }

  /**
   * The same path, written in two ways.
   *
   * @return iterable<string, array{string, string}>
   */
  public static function encodings(): iterable
  {
    yield 'space' => ['/thumbnail/my%20photo.png', '/thumbnail/my photo.png'];
    yield 'accents' => ['/thumbnail/%C3%A9t%C3%A9.png', "/thumbnail/\u{e9}t\u{e9}.png"];
    yield 'case of the encoding' => ['/thumbnail/%c3%a9t%c3%a9.png', '/thumbnail/%C3%A9t%C3%A9.png'];
    yield 'language' => ['/thumbnail/42%40fr/photo.png', '/thumbnail/42@fr/photo.png'];
    yield 'percent' => ['/thumbnail/100%25.png', '/thumbnail/100%.png'];
    yield 'question mark and hash' => ['/thumbnail/a%3Fb%23c.png', '/thumbnail/a?b#c.png'];
  }

  /**
   * @param string $path
   * @param string $samePath
   *
   * @return void
   */
  #[DataProvider('encodings')]
  public function testTheSignatureDoesNotDependOnTheEncoding(string $path, string $samePath): void
  {
    self::assertTrue($this->signer()->verify($samePath, $this->signature($path)));
    self::assertTrue($this->signer()->verify($path, $this->signature($path)));
  }

  /**
   * "+" is a character of a path, not a space, and a percent is decoded once.
   *
   * @return void
   */
  public function testAnotherPathIsNeverTheSameEncoding(): void
  {
    self::assertFalse($this->signer()->verify('/thumbnail/a b.png', $this->signature('/thumbnail/a+b.png')));
    self::assertFalse($this->signer()->verify('/thumbnail/a b.png', $this->signature('/thumbnail/a%2520b.png')));
  }

  /**
   * @return iterable<string, array{string, string|null}>
   */
  public static function invalidSignatures(): iterable
  {
    $signature = substr(hash_hmac('sha256', 'austral_entity_file.thumbnail|'.self::PATH, 'test-secret'), 0, 32);

    yield 'none' => [self::PATH, null];
    yield 'empty' => [self::PATH, ''];
    yield 'wrong' => [self::PATH, str_repeat('0', 32)];
    yield 'truncated' => [self::PATH, substr($signature, 0, 31)];
    yield 'one character' => [self::PATH, $signature[0]];
    yield 'not truncated' => [self::PATH, hash_hmac('sha256', 'austral_entity_file.thumbnail|'.self::PATH, 'test-secret')];
    yield 'uppercase' => [self::PATH, strtoupper($signature)];
    yield 'with a space' => [self::PATH, "{$signature} "];
    yield 'without the prefix of the thumbnails' => [self::PATH, substr(hash_hmac('sha256', self::PATH, 'test-secret'), 0, 32)];
    yield 'another size' => [str_replace('300x200', '301x200', self::PATH), $signature];
    yield 'another type' => [str_replace('/original/', '/desktop/', self::PATH), $signature];
    yield 'another entity' => [str_replace('/42/', '/43/', self::PATH), $signature];
    yield 'base URL' => ['/site'.self::PATH, $signature];
  }

  /**
   * @param string      $path
   * @param string|null $signature
   *
   * @return void
   */
  #[DataProvider('invalidSignatures')]
  public function testAnInvalidSignatureIsRefused(string $path, ?string $signature): void
  {
    self::assertFalse($this->signer()->verify($path, $signature));
  }

  /**
   * @return void
   */
  public function testAnotherSecretGivesAnotherSignature(): void
  {
    self::assertFalse(new ThumbnailSigner('other-secret')->verify(self::PATH, $this->signature(self::PATH)));
    self::assertNotSame($this->signer()->sign(self::PATH), new ThumbnailSigner('other-secret')->sign(self::PATH));
  }

  /**
   * @return iterable<string, array{string|null}>
   */
  public static function emptySecrets(): iterable
  {
    yield 'empty' => [''];
    yield 'null' => [null];
  }

  /**
   * Refused when it is used, not when the service is created: a project without thumbnail starts without secret.
   *
   * @param string|null $secret
   *
   * @return void
   */
  #[DataProvider('emptySecrets')]
  public function testAnEmptySecretIsRefused(?string $secret): void
  {
    $signer = new ThumbnailSigner($secret);
    self::assertFalse($signer->verify(self::PATH, null));

    foreach ([static fn (): string => $signer->sign(self::PATH), static fn (): bool => $signer->verify(self::PATH, str_repeat('0', 32))] as $use)
    {
      try
      {
        $use();
        self::fail('An empty secret is refused.');
      }
      catch (\InvalidArgumentException $exception)
      {
        self::assertStringContainsString('non-empty secret', $exception->getMessage());
      }
    }
  }

  /**
   * @return ThumbnailSigner
   */
  private function signer(): ThumbnailSigner
  {
    return new ThumbnailSigner('test-secret');
  }

  /**
   * Signature of a path.
   *
   * @param string $path
   *
   * @return string
   */
  private function signature(string $path): string
  {
    return substr($this->signer()->sign($path), -ThumbnailSigner::SIGNATURE_LENGTH);
  }
}
