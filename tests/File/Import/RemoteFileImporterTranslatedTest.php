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

namespace Austral\EntityFileBundle\Tests\File\Import;

use Austral\EntityFileBundle\Exception\RemoteFileImportException;
use Austral\EntityFileBundle\File\Import\RemoteFileImporter;
use Austral\EntityFileBundle\Tests\File\TranslatedFilesTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Import into a translated field: the file goes to the translation of the current language, and a language without
 * translation is refused before the download (FileUploader::checkCurrentTranslation()).
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(RemoteFileImporter::class)]
final class RemoteFileImporterTranslatedTest extends TranslatedFilesTestCase
{
  private const string URL = 'https://93.184.215.14/photo.png';

  public function testTheFileGoesToTheTranslationOfTheCurrentLanguage(): void
  {
    $this->page->setCurrentLanguage('en');

    $value = $this->importer()->import($this->page, 'image', self::URL);

    self::assertSame($value, $this->translate('en')->getImage());
    self::assertStringStartsWith('photo__UNIQID__', $value);
    self::assertFileExists("{$this->root}/uploads/page/image/{$value}");
    self::assertFileDoesNotExist("{$this->root}/uploads/page/image/photo__UNIQID__en.png", 'The former file of the language is deleted.');
    self::assertSame('photo__UNIQID__fr.png', $this->translate('fr')->getImage());
    self::assertFileExists("{$this->root}/uploads/page/image/photo__UNIQID__fr.png");
  }

  public function testALanguageWithoutTranslationIsRefused(): void
  {
    $this->page->setCurrentLanguage('de');
    $originals = $this->files('uploads/page');
    $temporaryFiles = glob(sys_get_temp_dir().'/austral-import-*');
    $client = new MockHttpClient(static function (): MockResponse {
      self::fail('Refused before the download.');
    });

    try
    {
      new RemoteFileImporter($this->mapping, $this->uploader(), '10M', 10.0, $client)->import($this->page, 'image', self::URL);
      self::fail('A RemoteFileImportException was expected.');
    }
    catch (RemoteFileImportException $exception)
    {
      self::assertSame(RemoteFileImportException::NO_TRANSLATION, $exception->getMessageKey());
      self::assertInstanceOf(\LogicException::class, $exception->getPrevious());
    }
    self::assertSame(0, $client->getRequestsCount());
    self::assertSame($originals, $this->files('uploads/page'));
    self::assertSame($temporaryFiles, glob(sys_get_temp_dir().'/austral-import-*'));
  }

  /**
   * @return RemoteFileImporter<object>
   */
  private function importer(): RemoteFileImporter
  {
    ob_start();
    imagepng(imagecreatetruecolor(20, 10));
    $png = (string) ob_get_clean();

    return new RemoteFileImporter($this->mapping, $this->uploader(), '10M', 10.0, new MockHttpClient([new MockResponse($png)]));
  }
}
