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

namespace Austral\EntityFileBundle\Tests\DependencyInjection;

use Austral\EntityFileBundle\DependencyInjection\AustralEntityFileExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The default croppers (desktop, tablet, mobile): their pictos are names of the design system of Austral 4
 * (austral-picto/<name>), shown in the tabs of the cropping of the upload modal.
 */
final class CropperConfigurationTest extends TestCase
{
  public function testTheDefaultCroppersHaveThePictosOfAustral4(): void
  {
    $container = new ContainerBuilder();
    $container->setParameter('kernel.bundles', []);
    new AustralEntityFileExtension()->load([[]], $container);

    /** @var array<string, array<string, string>> $croppers */
    $croppers = $container->getParameter('austral_entity_file.cropper');
    self::assertSame(
      ['desktop' => 'austral-picto/monitor', 'tablet' => 'austral-picto/pad', 'mobile' => 'austral-picto/smartphone'],
      array_map(static fn (array $cropper): string => $cropper['picto'], $croppers),
    );
  }
}
