<?php

namespace Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary;

/** Test stub storage for FakeStore. */
final class FakeDb
{
    public static array $data = [];

    /** Every value ever passed to dbSet(), in order (tests check that no plaintext key was ever written). */
    public static array $writes = [];
}
