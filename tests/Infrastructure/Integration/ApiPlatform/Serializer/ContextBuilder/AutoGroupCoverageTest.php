<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Integration\ApiPlatform\Serializer\ContextBuilder;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\State\SerializerContextBuilderInterface;
use App\Infrastructure\ApiPlatform\Serializer\ContextBuilder\AutoGroup;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * `AutoGroup` puts in every serialization context groups derived from the resource `shortName` and
 * the operation; the serializer then ignores any property that carries none of them, without an
 * error. This test replays the real `AutoGroup` on every declared operation, so that such a property
 * fails here instead of vanishing from a request or a response.
 *
 * It also holds the decision of `src/Presentation/AGENTS.md`: the resource is the response, so an
 * operation never declares another class as `output`.
 */
final class AutoGroupCoverageTest extends KernelTestCase
{
    private const string PRESENTATION = 'App\\Presentation\\';

    private const array WRITE_METHODS = ['POST', 'PUT', 'PATCH'];

    public function testEveryInputPropertyIsDenormalizedByItsOperation(): void
    {
        $violations = [];

        foreach ($this->operations() as [$resourceClass, $operation]) {
            $inputClass = $this->inputClass($resourceClass, $operation);

            if (null === $inputClass) {
                continue;
            }

            $groups = $this->autoGroups($operation, false);

            foreach ($this->propertiesOutside($inputClass, $groups) as $property) {
                $violations[] = sprintf('%s is never written by "%s" (groups: %s)', $property, $operation->getName(), implode(', ', $groups));
            }
        }

        self::assertSame([], $violations);
    }

    public function testEveryResourcePropertyIsNormalizedByAnOperation(): void
    {
        $violations = [];
        $groupsByResource = [];

        foreach ($this->operations() as [$resourceClass, $operation]) {
            if ('DELETE' === $operation->getMethod()) {
                continue;
            }

            $output = $operation->getOutput();
            $outputClass = null === $output ? $resourceClass : ($output['class'] ?? null);

            if (null === $outputClass) {
                continue;
            }

            if ($outputClass !== $resourceClass) {
                $violations[] = sprintf('"%s" answers with %s: the resource is the response (src/Presentation/AGENTS.md)', $operation->getName(), $outputClass);

                continue;
            }

            $groups = $this->autoGroups($operation, true);

            if ($this->propertiesOutside($resourceClass, $groups) === $this->publicProperties($resourceClass)) {
                $violations[] = sprintf('"%s" answers with an empty body: no property of %s is in %s', $operation->getName(), $resourceClass, implode(', ', $groups));
            }

            $groupsByResource[$resourceClass] = array_merge($groupsByResource[$resourceClass] ?? [], $groups);
        }

        foreach ($groupsByResource as $resourceClass => $groups) {
            foreach ($this->propertiesOutside($resourceClass, array_unique($groups)) as $property) {
                $violations[] = sprintf('%s is never read: no operation of the resource carries one of its groups', $property);
            }
        }

        self::assertSame([], $violations);
    }

    /**
     * @return iterable<array{class-string, HttpOperation}>
     */
    private function operations(): iterable
    {
        self::bootKernel();
        $container = self::getContainer();

        /** @var ResourceNameCollectionFactoryInterface $names */
        $names = $container->get(ResourceNameCollectionFactoryInterface::class);
        /** @var ResourceMetadataCollectionFactoryInterface $metadata */
        $metadata = $container->get(ResourceMetadataCollectionFactoryInterface::class);

        foreach ($names->create() as $resourceClass) {
            if (!str_starts_with($resourceClass, self::PRESENTATION)) {
                continue;
            }

            foreach ($metadata->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    if ($operation instanceof HttpOperation && !$operation instanceof NotExposed) {
                        yield [$resourceClass, $operation];
                    }
                }
            }
        }
    }

    /**
     * @param class-string $resourceClass
     *
     * @return class-string|null
     */
    private function inputClass(string $resourceClass, HttpOperation $operation): ?string
    {
        if (!in_array($operation->getMethod(), self::WRITE_METHODS, true) || false === $operation->canDeserialize()) {
            return null;
        }

        $input = $operation->getInput();

        return null === $input ? $resourceClass : ($input['class'] ?? null);
    }

    /**
     * @return list<string>
     */
    private function autoGroups(HttpOperation $operation, bool $normalization): array
    {
        $decorated = $this->createStub(SerializerContextBuilderInterface::class);
        $decorated->method('createFromRequest')->willReturn(['operation' => $operation]);

        $context = new AutoGroup($decorated)->createFromRequest(new Request(), $normalization);

        return array_values($context['groups']);
    }

    /**
     * Public properties of $class, and of the Presentation objects nested in it, that carry none of
     * $groups — written `Class::$property`.
     *
     * @param class-string $class
     * @param list<string> $groups
     *
     * @return list<string>
     */
    private function propertiesOutside(string $class, array $groups): array
    {
        $outside = [];

        foreach ($this->reflectedProperties($class) as $property) {
            $propertyGroups = [];
            foreach ($property->getAttributes(Groups::class) as $attribute) {
                $propertyGroups = [...$propertyGroups, ...$attribute->newInstance()->groups];
            }

            if ([] === array_intersect($propertyGroups, $groups)) {
                $outside[] = sprintf('%s::$%s', $class, $property->getName());

                continue;
            }

            $type = $property->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin() && str_starts_with($type->getName(), self::PRESENTATION)) {
                /** @var class-string $nested */
                $nested = $type->getName();
                $outside = [...$outside, ...$this->propertiesOutside($nested, $groups)];
            }
        }

        return $outside;
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function publicProperties(string $class): array
    {
        return array_map(
            static fn (ReflectionProperty $property): string => sprintf('%s::$%s', $class, $property->getName()),
            $this->reflectedProperties($class),
        );
    }

    /**
     * @param class-string $class
     *
     * @return list<ReflectionProperty>
     */
    private function reflectedProperties(string $class): array
    {
        return array_values(array_filter(
            new ReflectionClass($class)->getProperties(ReflectionProperty::IS_PUBLIC),
            static fn (ReflectionProperty $property): bool => !$property->isStatic(),
        ));
    }
}
