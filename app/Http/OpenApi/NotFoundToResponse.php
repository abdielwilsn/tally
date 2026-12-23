<?php

namespace App\Http\OpenApi;

use Dedoc\Scramble\Extensions\ExceptionToResponseExtension;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types as OpenApiTypes;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Database\RecordsNotFoundException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Documents the sanitized 404 body rendered in bootstrap/app.php.
 */
class NotFoundToResponse extends ExceptionToResponseExtension
{
    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType
            && ($type->isInstanceOf(RecordsNotFoundException::class) || $type->isInstanceOf(NotFoundHttpException::class));
    }

    public function toResponse(Type $type): Response
    {
        $responseBodySchema = (new OpenApiTypes\ObjectType)
            ->addProperty('message', (new OpenApiTypes\StringType)->example('Resource not found.'))
            ->addProperty('code', (new OpenApiTypes\StringType)->enum(['not_found']))
            ->setRequired(['message', 'code']);

        return Response::make(404)
            ->setDescription('Not found')
            ->setContent('application/json', Schema::fromType($responseBodySchema));
    }

    public function reference(ObjectType $type): Reference
    {
        return new Reference('responses', 'NotFound', $this->components);
    }
}
