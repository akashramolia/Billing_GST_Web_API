<?php

declare(strict_types=1);

namespace App\Domain\BankStatements;

use Closure;
use PrinsFrank\PdfParser\Document\Dictionary\Decorator\EncryptDictionary;
use PrinsFrank\PdfParser\Document\Security\FileEncryptionKey;
use PrinsFrank\PdfParser\Document\Security\StandardSecurity;
use SensitiveParameter;

/** Tries a list of passwords on a PDF that is parsed only once, and reports the one that opened it. */
final readonly class TryPasswords extends StandardSecurity
{
    /**
     * @param  iterable<string>  $passwords
     * @param  Closure(string): void  $opened
     */
    public function __construct(
        #[SensitiveParameter] private iterable $passwords,
        private Closure $opened,
    ) {
        parent::__construct();
    }

    public function getFileEncryptionKey(EncryptDictionary $encryptDictionary, string $firstID): ?FileEncryptionKey
    {
        // Many PDFs are "protected" with an empty password: they open for everyone.
        $key = parent::getFileEncryptionKey($encryptDictionary, $firstID);
        if ($key !== null) {
            return $key;
        }
        foreach ($this->passwords as $password) {
            // A PDF can have two passwords, and PDF readers take either: the one for opening and the owner's.
            $key = (new StandardSecurity($password, $password))->getFileEncryptionKey($encryptDictionary, $firstID);
            if ($key !== null) {
                ($this->opened)($password);

                return $key;
            }
        }

        return null;
    }
}
