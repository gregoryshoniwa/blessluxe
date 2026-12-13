<?php

namespace App\Services\AI\Tools;

use App\Services\AI\AgentContext;

class ToolRegistry
{
    /** @var array<string, AiTool> */
    private array $tools = [];

    public function __construct()
    {
        $this->register(new SearchProductsTool());
        $this->register(new ViewProductTool());
        $this->register(new CheckInventoryTool());
        $this->register(new ManageCartTool());
        $this->register(new ManageWishlistTool());
        $this->register(new CheckOrderStatusTool());
        $this->register(new ApplyDiscountTool());
        $this->register(new GetRecommendationsTool());
        $this->register(new BrowseWebsiteTool());
        $this->register(new CreateOrderTool());
        $this->register(new SendEmailTool());
        $this->register(new SetReminderTool());
        $this->register(new AskForPersonTool());
        $this->register(new RememberCustomerTool());
        $this->register(new SearchWebTool());
        $this->register(new SendTutorialTool());
    }

    /**
     * Tools that exist for one channel and are never offered to the website
     * widget or the voice session: they appear only when a channel names them.
     */
    public const CHANNEL_ONLY = ['ask_for_person', 'remember_customer', 'search_web', 'send_tutorial'];

    public function register(AiTool $tool): void
    {
        $this->tools[$tool->definition()['name']] = $tool;
    }

    public function get(string $name): ?AiTool
    {
        return $this->tools[$name] ?? null;
    }

    /** @return list<array> Tool definitions for Gemini's functionDeclarations. */
    public function definitions(?array $only = null): array
    {
        $tools = array_filter($this->tools, fn (AiTool $t, string $name) => $only === null
            ? ! in_array($name, self::CHANNEL_ONLY, true)
            : in_array($name, $only, true), ARRAY_FILTER_USE_BOTH);

        return array_values(array_map(fn (AiTool $t) => $t->definition(), $tools));
    }

    public function execute(string $name, array $params, AgentContext $context): array
    {
        $tool = $this->get($name);
        if (! $tool) return ['success' => false, 'error' => "Unknown tool: {$name}"];
        try {
            return $tool->execute($params, $context);
        } catch (\Throwable $e) {
            \Log::warning("[tool:{$name}] ".$e->getMessage());
            return ['success' => false, 'error' => 'Tool failed: '.$e->getMessage()];
        }
    }
}
