<?php

namespace App\Domains\Mirror\Actions;

class ResolveMirrorReferenceTask
{
    /**
     * The reference a mirrored version is stored under. A full sync compares
     * it with the stored one to skip unchanged versions, so both must derive
     * it here.
     *
     * The reference ends up in dist archive paths and URLs, which only take
     * hexadecimal references. Registries that are not backed by Git use other
     * formats, such as "tags/1.0.0" for SVN, so those are hashed instead.
     *
     * @param  array<string, mixed>  $composerJson
     */
    public function handle(array $composerJson, string $version): string
    {
        $reference = $composerJson['dist']['reference'] ?? $composerJson['source']['reference'] ?? null;

        if (! is_scalar($reference) || (string) $reference === '') {
            return hash('sha256', $version.json_encode($composerJson));
        }

        $reference = (string) $reference;

        if (preg_match('/^[a-f0-9]+\z/', $reference) === 1) {
            return $reference;
        }

        return sha1($reference);
    }
}
