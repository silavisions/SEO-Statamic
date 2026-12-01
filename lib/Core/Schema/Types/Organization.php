<?php

declare(strict_types=1);

namespace SilaSeo\Core\Schema\Types;

/**
 * schema.org/Organization — the publishing entity behind the site.
 */
class Organization extends AbstractSchemaType
{
    /** schema.org types that may stand for the site's organization. */
    public const TYPES = [
        'Organization', 'EducationalOrganization', 'CollegeOrUniversity', 'School', 'LocalBusiness',
        'Corporation', 'NGO', 'OnlineBusiness', 'OnlineStore', 'Store', 'MedicalOrganization',
        'NewsMediaOrganization', 'GovernmentOrganization', 'ProfessionalService',
    ];

    private string $schemaType = 'Organization';

    public function __construct(string $name, string $url)
    {
        $this->set('name', $name)->set('url', $url);
    }

    public function type(): string
    {
        return $this->schemaType;
    }

    /**
     * A more specific organization type (EducationalOrganization, LocalBusiness...).
     * Anything not in {@see self::TYPES} is ignored.
     */
    public function ofType(?string $type): static
    {
        if (is_string($type) && in_array($type, self::TYPES, true)) {
            $this->schemaType = $type;
        }

        return $this;
    }

    public function logo(?string $url): static
    {
        return $this->set('logo', $url);
    }

    /**
     * @param list<string> $urls Social/profile URLs (sameAs).
     */
    public function sameAs(array $urls): static
    {
        return $this->set('sameAs', array_values(array_filter($urls)));
    }

    public function telephone(?string $telephone): static
    {
        return $this->set('telephone', $telephone);
    }

    public function email(?string $email): static
    {
        return $this->set('email', $email);
    }
}