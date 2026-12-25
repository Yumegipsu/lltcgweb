-- Physical collection: real-life cards a player records on their profile.
-- Separate from tcg_collection (in-game cards); never used for decks or matches.
-- Production applies the same schema through tcgDbRunMigrationOnce('physical_collection_20261225')
-- in db.php (tcgDbEnsurePhysicalCollectionSchema).
CREATE TABLE IF NOT EXISTS tcg_physical_collection (
    discord_id TEXT NOT NULL,
    card_no TEXT NOT NULL,
    qty INTEGER NOT NULL DEFAULT 1,
    added_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (discord_id, card_no)
);
CREATE INDEX IF NOT EXISTS idx_tcg_physical_collection_recent ON tcg_physical_collection (discord_id, updated_at);
CREATE TABLE IF NOT EXISTS tcg_physical_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    discord_id TEXT NOT NULL,
    card_no TEXT NOT NULL,
    qty INTEGER NOT NULL,
    created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_tcg_physical_log_user ON tcg_physical_log (discord_id, id);
