<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ValidationTrait;
use App\Entity\Calendar;
use App\Entity\Club;
use App\Entity\Resource;
use App\Exception\ApiProblemException;
use App\Permission\Scope;
use App\Security\ScopeVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Validator\ValidatorInterface;

abstract class AbstractApiController extends AbstractController
{
    use ValidationTrait;

    protected function validateDto(object $dto, ValidatorInterface $validator): void
    {
        $this->validate($dto, $validator);
    }

    /** 403 `forbidden` (same answer as the voters) unless the user holds `$scope` on the club, calendar or resource. */
    protected function requireScope(Scope $scope, Club|Calendar|Resource $subject): void
    {
        $this->denyAccessUnlessGranted(ScopeVoter::attribute($scope), $subject);
    }

    protected function hasScope(Scope $scope, Club|Calendar|Resource $subject): bool
    {
        return $this->isGranted(ScopeVoter::attribute($scope), $subject);
    }

    protected function decodeJson(Request $request): array
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            throw self::invalidJson('Invalid JSON body');
        }

        return $data;
    }

    /** 400 `code: invalid_request`: the body is no JSON object (or not of the expected shape). */
    protected static function invalidJson(string $message, ?\Throwable $previous = null): ApiProblemException
    {
        return new ApiProblemException(400, $message, 'invalid_request', null, [], $previous);
    }
}
