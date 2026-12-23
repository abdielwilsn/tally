<?php

namespace App\Http\OpenApi;

use App\Exceptions\BusinessException;
use Dedoc\Scramble\Extensions\ExceptionToResponseExtension;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types as OpenApiTypes;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Support\Str;
use ReflectionClass;

/**
 * Documents every BusinessException from the exception itself (its status,
 * code and default message), so the API docs cannot drift from what the
 * application actually returns.
 */
class BusinessExceptionToResponse extends ExceptionToResponseExtension
{
    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType && $type->isInstanceOf(BusinessException::class);
    }

    public function toResponse(Type $type): ?Response
    {
        if (! $type instanceof ObjectType || ! is_subclass_of($type->name, BusinessException::class)) {
            return null;
        }

        $exception = $this->instantiateException($type->name);

        $responseBodySchema = (new OpenApiTypes\ObjectType)
            ->addProperty('message', (new OpenApiTypes\StringType)->setDescription('Human-readable explanation.')->example($exception->getMessage() ?: null))
            ->addProperty('code', (new OpenApiTypes\StringType)->enum([$exception->errorCode()])->setDescription('Stable machine-readable error code.'))
            ->setRequired(['message', 'code']);

        return Response::make($exception->httpStatus())
            ->setDescription(Str::headline(class_basename($type->name)))
            ->setContent('application/json', Schema::fromType($responseBodySchema));
    }

    public function reference(ObjectType $type): Reference
    {
        return new Reference('responses', Str::start($type->name, '\\'), $this->components);
    }

    /**
     * @param  class-string<BusinessException>  $exceptionClass
     */
    private function instantiateException(string $exceptionClass): BusinessException
    {
        $exceptionReflection = new ReflectionClass($exceptionClass);
        $constructor = $exceptionReflection->getConstructor();

        return $constructor === null || $constructor->getNumberOfRequiredParameters() === 0
            ? $exceptionReflection->newInstance()
            : $exceptionReflection->newInstanceWithoutConstructor();
    }
}
