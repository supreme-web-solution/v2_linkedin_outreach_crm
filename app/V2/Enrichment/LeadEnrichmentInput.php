<?php

namespace App\V2\Enrichment;

class LeadEnrichmentInput
{
    public function __construct(
        public readonly ?string $firstName = null,
        public readonly ?string $lastName = null,
        public readonly ?string $linkedinUrl = null,
        public readonly ?string $linkedinIdentifier = null,
        public readonly ?string $companyName = null,
        public readonly ?string $companyDomain = null,
        public readonly ?string $existingEmail = null,
        public readonly ?string $existingPhone = null,
        // Look for a phone only: an email lookup is not run (and not paid for).
        public readonly bool $phoneOnly = false,
    ) {}

    public function linkedinUrlOrBuild(): ?string
    {
        if ($this->linkedinUrl) {
            return $this->linkedinUrl;
        }

        $id = trim((string) ($this->linkedinIdentifier ?? ''));
        if ($id === '') {
            return null;
        }

        if (str_contains($id, 'linkedin.com')) {
            return $id;
        }

        return 'https://www.linkedin.com/in/'.$id;
    }

    /** The same person, with only the phone to look for. */
    public function withPhoneOnly(): self
    {
        return new self(
            firstName: $this->firstName,
            lastName: $this->lastName,
            linkedinUrl: $this->linkedinUrl,
            linkedinIdentifier: $this->linkedinIdentifier,
            companyName: $this->companyName,
            companyDomain: $this->companyDomain,
            existingEmail: $this->existingEmail,
            existingPhone: $this->existingPhone,
            phoneOnly: true,
        );
    }

    public function needsEmail(): bool
    {
        return ! $this->phoneOnly && ($this->existingEmail ?? '') === '';
    }

    public function needsPhone(): bool
    {
        return ($this->existingPhone ?? '') === '';
    }

    public function needsExternalEnrichment(): bool
    {
        return $this->needsEmail() || $this->needsPhone();
    }
}
