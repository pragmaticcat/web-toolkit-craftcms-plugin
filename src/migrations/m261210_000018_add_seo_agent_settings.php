<?php

namespace pragmatic\webtoolkit\migrations;

use craft\db\Migration;

/**
 * Adds the per-site settings that prepare the site for AI agents: robots.txt policy for
 * AI crawlers, llms.txt and openapi.json, and Markdown responses.
 */
class m261210_000018_add_seo_agent_settings extends Migration
{
    private const TABLE = '{{%pragmatic_toolkit_seo_meta_site_settings}}';

    /**
     * Add the columns.
     *
     * @return bool Migration result.
     */
    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::TABLE)) {
            return true;
        }
        foreach ($this->columns() as $name => $definition) {
            if (!$this->db->columnExists(self::TABLE, $name)) {
                $this->addColumn(self::TABLE, $name, $definition);
            }
        }
        return true;
    }

    /**
     * Drop the columns.
     *
     * @return bool Migration result.
     */
    public function safeDown(): bool
    {
        if (!$this->db->tableExists(self::TABLE)) {
            return true;
        }
        foreach (array_keys($this->columns()) as $name) {
            if ($this->db->columnExists(self::TABLE, $name)) {
                $this->dropColumn(self::TABLE, $name);
            }
        }
        return true;
    }

    /**
     * @return array<string,mixed>
     */
    private function columns(): array
    {
        return [
            'aiCrawlers' => $this->string(16)->notNull()->defaultValue('allow'),
            'agentFilesEnabled' => $this->boolean()->notNull()->defaultValue(true),
            'markdownResponses' => $this->boolean()->notNull()->defaultValue(false),
            'llmsTxtIntro' => $this->text(),
        ];
    }
}
