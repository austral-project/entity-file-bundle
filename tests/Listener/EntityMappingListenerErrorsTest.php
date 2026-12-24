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

namespace Austral\EntityFileBundle\Tests\Listener;

use Austral\EntityBundle\EntityAttributes\EntitiesAttributes;
use Austral\EntityBundle\EntityAttributes\EntityAttributes;
use Austral\EntityBundle\Event\EntityMappingEvent;
use Austral\EntityBundle\Mapping\EntityMapping;
use Austral\EntityBundle\Mapping\Mapping;
use Austral\EntityFileBundle\Attribute\UploadParameters;
use Austral\EntityFileBundle\Configuration\CropperConfiguration;
use Austral\EntityFileBundle\Configuration\ImageSizeConfiguration;
use Austral\EntityFileBundle\Configuration\UploadsConfiguration;
use Austral\EntityFileBundle\Listener\EntityMappingListener;
use Austral\EntityFileBundle\Tests\Fixtures\DocumentEntity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * Error messages of a file field: uploads.<rule>.errors, then the default messages.
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
#[CoversClass(EntityMappingListener::class)]
final class EntityMappingListenerErrorsTest extends TestCase
{
  /**
   * @return iterable<string, array{array<string, mixed>, string, string}>
   */
  public static function rules(): iterable
  {
    yield 'both messages' => [['errors' => ['maxSize' => 'invoice.too_big', 'mimeTypes' => 'invoice.not_a_pdf']], 'invoice.too_big', 'invoice.not_a_pdf'];
    yield 'size only' => [['errors' => ['maxSize' => 'invoice.too_big']], 'invoice.too_big', 'file.errors.mimeTypes'];
    yield 'MIME types only' => [['errors' => ['mimeTypes' => 'invoice.not_a_pdf']], 'file.errors.maxSize', 'invoice.not_a_pdf'];
    yield 'no message' => [[], 'file.errors.maxSize', 'file.errors.mimeTypes'];
    yield 'empty messages' => [['errors' => ['maxSize' => null, 'mimeTypes' => '']], 'file.errors.maxSize', 'file.errors.mimeTypes'];
  }

  /**
   * @param array<string, mixed> $rule
   * @param string               $maxSize
   * @param string               $mimeTypes
   *
   * @return void
   */
  #[DataProvider('rules')]
  public function testTheMessagesOfTheRuleThenTheDefaultOnes(array $rule, string $maxSize, string $mimeTypes): void
  {
    $uploadParameters = new UploadParameters('invoice');
    $uploadParameters->keyname = 'document';

    $this->map($uploadParameters, ['invoice' => $rule]);

    self::assertSame($maxSize, $uploadParameters->errorMaxSize);
    self::assertSame($mimeTypes, $uploadParameters->errorMimeTypes);
  }

  /**
   * Maps the field "document" of DocumentEntity, which updates its upload parameters.
   *
   * @param UploadParameters                    $uploadParameters
   * @param array<string, array<string, mixed>> $uploads
   *
   * @return void
   */
  private function map(UploadParameters $uploadParameters, array $uploads): void
  {
    $entityAttributes = $this->createStub(EntityAttributes::class);
    $entityAttributes->method('getClassname')->willReturn(DocumentEntity::class);
    $entityAttributes->method('getSlugger')->willReturn('document_entity');
    $entityAttributes->method('getFieldsAttributes')->willReturn(['document' => [$uploadParameters]]);
    $entitiesAttributes = $this->createStub(EntitiesAttributes::class);
    $entitiesAttributes->method('all')->willReturn([DocumentEntity::class => $entityAttributes]);
    $mapping = $this->createStub(Mapping::class);
    $mapping->method('getEntityMapping')->willReturn(new EntityMapping(DocumentEntity::class, 'document_entity'));

    $cropperConfiguration = new CropperConfiguration([]);
    $listener = new EntityMappingListener(new ParameterBag(), new UploadsConfiguration($uploads, $cropperConfiguration), $cropperConfiguration, $this->createStub(ImageSizeConfiguration::class));
    $listener->mapping(new EntityMappingEvent($mapping, $entitiesAttributes));
  }
}
