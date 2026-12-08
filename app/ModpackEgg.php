<?php

namespace Pterodactyl\BlueprintFramework\Extensions\modpackinstaller;

/**
 * The extension's own egg, "Modpack server pack" (app/eggs/modpack-server.json). It is imported only when an
 * administrator presses the button on the admin page; nothing else imports it. Its ID is kept in the extension's
 * settings (our value). Uninstalling the extension does not remove it; servers using it keep working.
 */
class ModpackEgg
{
    public const NAME = 'Modpack server pack';

    public const SETTING = 'egg_id';

    private object $blueprint;

    /** @param object|null $blueprint a Blueprint extension library (dbGet/dbSet); the client library when omitted */
    public function __construct(private PanelGateway $panel, ?object $blueprint = null)
    {
        $this->blueprint = $blueprint ?? app(\Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Client\BlueprintClientLibrary::class);
    }

    public static function file(): string
    {
        return __DIR__ . '/eggs/modpack-server.json';
    }

    /** @return array{id:int,nest_id:int,name:string,startup:string,images:list<string>}|null the imported egg, if it still exists */
    public function current(): ?array
    {
        $id = $this->blueprint->dbGet('modpackinstaller', self::SETTING);
        if (!is_numeric($id) || (int) $id < 1) {
            return null;
        }
        $egg = $this->panel->egg((int) $id);

        return $egg !== null && $egg['name'] === self::NAME ? $egg : null;
    }

    /**
     * Imports the egg into the nest, or updates the existing one in place (never a second copy).
     *
     * @return array{action:string,id:int}
     */
    public function importOrUpdate(int $nestId): array
    {
        $current = $this->current();
        if ($current !== null) {
            $this->panel->updateEgg($current['id'], self::file());

            return ['action' => 'updated', 'id' => $current['id']];
        }
        $id = $this->panel->importEgg(self::file(), $nestId);
        $this->blueprint->dbSet('modpackinstaller', self::SETTING, $id);

        return ['action' => 'imported', 'id' => $id];
    }
}
