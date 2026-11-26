<?php

namespace App\Services;

use App\Exceptions\McpToolException;
use App\Http\Controllers\API\FinancialController;
use App\Http\Controllers\API\FIPILIPIMarketController;
use App\Http\Controllers\API\FIPILIPITradingController;
use App\Http\Controllers\API\IndexController;
use App\Http\Controllers\API\RecentEarningsController;
use App\Http\Controllers\API\SectorController;
use App\Http\Controllers\API\SectorFundamentalsController;
use App\Http\Controllers\API\StockController;
use App\Http\Controllers\API\StocksMomentumController;
use App\Http\Controllers\API\UinSettlementController;
use App\Models\JournalEntry;
use App\Models\JournalInsight;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class McpToolService
{
    private const FLOW_METRICS = ['buying_volume', 'buying_value', 'selling_volume', 'selling_value', 'net_buy_sell'];

    private const EARNINGS_SORT_FIELDS = ['latest_period', 'revenue_qoq', 'eps_qoq', 'revenue_yoy', 'eps_yoy', 'revenue_ttm', 'eps_ttm'];

    private const JOURNAL_DATE = ['type' => 'string', 'description' => 'YYYY-MM-DD, calendar day in Pakistan time (PKT)'];

    private const JOURNAL_TAGS = ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => JournalService::MAX_TAGS, 'description' => 'Tags, usually PSX stock or index symbols (e.g. OGDC, KSE100) plus free-form labels (e.g. FOMO). Stored uppercase.'];

    private const INDICATOR_TIMEFRAMES = ['1D' => ['1D', 'daily'], '1W' => ['1W', 'weekly'], '1M' => ['1M', 'monthly']];

    private const KNOWLEDGE_SCOPES = ['psx', 'market', 'commodity', 'sector', 'company'];

    // Mirrors COMMODITIES in psx-knowledge-bot/pipeline.py
    private const KNOWLEDGE_COMMODITIES = ['gold', 'silver', 'platinum', 'copper', 'aluminium', 'crude_oil', 'natural_gas', 'lng', 'coal', 'iron_ore', 'steel', 'cotton', 'wheat', 'sugar', 'palm_oil', 'urea'];

    private const KNOWLEDGE_TOPICS = ['characteristics', 'business_model', 'revenue_driver', 'cost_driver', 'demand_driver', 'supply_chain', 'competition', 'financing', 'macro', 'geopolitics', 'commodity', 'regulation', 'risk', 'valuation', 'technical', 'concept'];

    private const KNOWLEDGE_TOPIC = ['type' => 'string', 'enum' => self::KNOWLEDGE_TOPICS, 'description' => 'characteristics (cyclical, capital intensive…), business_model (what it sells, products, how it earns), revenue_driver, cost_driver, demand_driver, supply_chain (inputs, suppliers, customers, logistics), competition (structural edges vs peers, entry barriers), financing (debt, interest rates), macro (rates, PKR, inflation, fiscal policy), geopolitics, commodity (how a commodity price reaches companies), regulation, risk, valuation, technical (chart and trading concepts), concept'];

    private const SECTOR_DATA_MONTHS = 13;

    private const PKT_FISCAL_YEAR_START_MONTH = 7;

    private const SOURCE_MAX_CHARS = 50000;

    // Matches the bot's RESEARCH_MAX_AGE_DAYS, so research the nightly cleanup has not yet removed is still hidden.
    private const RESEARCH_MAX_AGE_DAYS = 120;

    public function __construct(private JournalService $journal)
    {
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->handlers());
    }

    public function call(string $name, array $args)
    {
        $handler = $this->handlers()[$name] ?? null;
        if ($handler === null) {
            throw new McpToolException("Unknown tool: {$name}");
        }

        return $this->{$handler}($args);
    }

    private function handlers(): array
    {
        return [
            'list_stocks' => 'listStocks',
            'get_stock' => 'getStock',
            'list_sectors' => 'listSectors',
            'get_sector_stocks' => 'getSectorStocks',
            'list_indices' => 'listIndices',
            'get_index_constituents' => 'getIndexConstituents',
            'get_financial_statements' => 'getFinancialStatements',
            'get_earnings_growth' => 'getEarningsGrowth',
            'get_sector_fundamentals' => 'getSectorFundamentals',
            'get_price_history' => 'getPriceHistory',
            'get_indicators' => 'getIndicators',
            'get_signals' => 'getSignals',
            'get_fipi_lipi_sector_flows' => 'getFipiLipiSectorFlows',
            'get_fipi_lipi_market_flows' => 'getFipiLipiMarketFlows',
            'get_uin_settlement' => 'getUinSettlement',
            'list_journal_entries' => 'listJournalEntries',
            'create_journal_entry' => 'createJournalEntry',
            'update_journal_entry' => 'updateJournalEntry',
            'delete_journal_entry' => 'deleteJournalEntry',
            'list_journal_tags' => 'listJournalTags',
            'list_journal_insights' => 'listJournalInsights',
            'get_learning_and_research' => 'getLearningAndResearch',
            'get_sector_learning' => 'getSectorKnowledge',
            'get_company_learning' => 'getCompanyKnowledge',
            'search_learning' => 'searchKnowledge',
            'get_research' => 'getResearchOutlooks',
            'get_source_text' => 'getKnowledgeSource',
        ];
    }

    public function definitions(): array
    {
        return [
            [
                'name' => 'get_learning_and_research',
                'description' => 'START HERE: call this for every question about PSX stocks, sectors, the market, Pakistan\'s economy, interest rates, the rupee, geopolitics or commodities (gold, silver, oil…), alongside the price and financial tools. Returns the user\'s own LEARNING (timeless rules on how a company, sector, the economy or a commodity market works, curated from expert talks, videos, notes and books) and RESEARCH (dated broker expectations and talk statements from the last ' . self::RESEARCH_MAX_AGE_DAYS . ' days). Pass symbol, sector, commodity and/or query (keywords for the theme, e.g. "interest rate cut", "Hormuz", "coal prices"); market-wide research (rates, PKR, inflation, commodities, KSE-100) is always included. Base the reasoning on the learning, cite notes by source title, give each research item with its date and age, and name what is missing as a knowledge gap. Drill down with get_company_learning, get_sector_learning, search_learning, get_research and get_source_text.',
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => ['type' => 'string', 'description' => 'PSX ticker symbol, e.g. LUCK; returns company and sector learning and research'],
                        'sector' => ['type' => 'string', 'description' => 'Sector name or UUID (ignored when symbol is given)'],
                        'commodity' => ['type' => 'string', 'enum' => self::KNOWLEDGE_COMMODITIES, 'description' => 'Commodity market learning and research'],
                        'query' => ['type' => 'string', 'description' => 'Keywords for the theme of the question, searched across all learning'],
                    ],
                ],
            ],
            [
                'name' => 'list_stocks',
                'description' => 'List PSX stocks with symbol, company name, sector, shariah flag and market cap. Use search to find a company by name or symbol substring.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'search' => ['type' => 'string', 'description' => 'Case-insensitive substring of symbol or company name'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 500],
                    ],
                ],
            ],
            [
                'name' => 'get_stock',
                'description' => 'Full profile for one stock by symbol: sector, exchange, market cap, shares outstanding, free float, latest OHLCV price, index memberships with weightages, and the last 30 days of price history.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => ['type' => 'string', 'description' => 'PSX ticker symbol, e.g. OGDC'],
                    ],
                    'required' => ['symbol'],
                ],
            ],
            [
                'name' => 'list_sectors',
                'description' => 'List PSX sectors with stock counts. Optionally include aggregate sector market cap and sector P/E ratios.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'include_market_cap' => ['type' => 'boolean', 'default' => false],
                        'include_pe' => ['type' => 'boolean', 'default' => false],
                        'date' => ['type' => 'string', 'description' => 'P/E calculation date (YYYY-MM-DD), defaults to today; only used with include_pe'],
                    ],
                ],
            ],
            [
                'name' => 'get_sector_stocks',
                'description' => 'All stocks in one sector (by sector name or sector id), sorted by market cap descending, each with latest OHLCV price.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'sector' => ['type' => 'string', 'description' => 'Sector name (case-insensitive, substring ok) or sector UUID'],
                    ],
                    'required' => ['sector'],
                ],
            ],
            [
                'name' => 'list_indices',
                'description' => 'List PSX market indices (KSE100 etc.) with constituent counts and latest index level.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
            ],
            [
                'name' => 'get_index_constituents',
                'description' => 'Constituent stocks of an index by index symbol (e.g. KSE100), ordered by index weightage descending, each with sector and latest price.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'index_symbol' => ['type' => 'string', 'description' => 'Index symbol, e.g. KSE100'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    ],
                    'required' => ['index_symbol'],
                ],
            ],
            [
                'name' => 'get_financial_statements',
                'description' => 'As-reported financial statements (income statement, balance sheet, cash flow and ratio tables) for one stock, quarterly or annual, in PKR. Returns tables of rows (line items) by period columns.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => ['type' => 'string'],
                        'period_type' => ['type' => 'string', 'enum' => ['quarterly', 'annual']],
                    ],
                    'required' => ['symbol', 'period_type'],
                ],
            ],
            [
                'name' => 'get_earnings_growth',
                'description' => 'Quarterly revenue and diluted EPS growth per stock: QoQ, YoY and TTM-over-TTM percentages, with latest reported period. Covers every active stock; filter by symbol or sector, or sort market-wide to rank growers. TTM values are null unless all four trailing quarters exist. Growth is quarterly — month-over-month does not exist for financials.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => ['type' => 'string', 'description' => 'Return only this stock'],
                        'sector' => ['type' => 'string', 'description' => 'Case-insensitive sector name substring'],
                        'sort_by' => ['type' => 'string', 'enum' => self::EARNINGS_SORT_FIELDS, 'default' => 'latest_period', 'description' => 'Sorted descending; nulls last'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50],
                    ],
                ],
            ],
            [
                'name' => 'get_sector_fundamentals',
                'description' => 'Monthly industry data for a sector: production, sales, dispatches, offtake and similar volumes (e.g. cement dispatches, petroleum product sales, car sales, urea/DAP offtake), split by dimensions such as company, product, region or plant; the dimension keys differ per sector. Call without sector to list the sectors that have data. With sector it returns the available dimensions and values, then the matching series rows: values for the latest months plus, per row, the latest month with MoM %, YoY % (same month last year) and fiscal-year-to-date (July-June) vs the same months last year. A dimension value of TOTAL is the sum across that dimension (company TOTAL = the industry). This is reported volume data, the earliest hard evidence of how a quarter is going before results.',
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'sector' => ['type' => 'string', 'description' => 'Sector name (case-insensitive, substring ok) or sector UUID. Omit to list sectors with data.'],
                        'filters' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'Dimension key → value, keys and values from the dimensions list, e.g. {"company": "LUCK", "region": "North"}'],
                        'start_month' => ['type' => 'string', 'description' => 'Mon-YY, e.g. Jul-25. Defaults to the latest months'],
                        'end_month' => ['type' => 'string', 'description' => 'Mon-YY'],
                        'months' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60, 'default' => self::SECTOR_DATA_MONTHS, 'description' => 'How many latest periods of values to return when start_month is not given'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 300, 'default' => 50, 'description' => 'Rows, largest latest value first'],
                    ],
                ],
            ],
            [
                'name' => 'get_price_history',
                'description' => 'Daily OHLCV price history for one stock by symbol, ascending by date. Amounts in PKR.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => ['type' => 'string'],
                        'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'end_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 250, 'description' => 'Most recent N rows within the range'],
                    ],
                    'required' => ['symbol'],
                ],
            ],
            [
                'name' => 'get_indicators',
                'description' => 'Latest computed technical indicators for one stock: EMA (periods 6/10/22/55/100/200), RSI(14) with signal line, MACD (line/signal/histogram) and Klinger, per timeframe (1D daily, 1W weekly, 1M monthly). Returns the most recent values on or before the given date.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => ['type' => 'string'],
                        'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD cutoff, defaults to latest available'],
                        'timeframes' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['1D', '1W', '1M']], 'description' => 'Defaults to all three'],
                    ],
                    'required' => ['symbol'],
                ],
            ],
            [
                'name' => 'get_signals',
                'description' => 'Momentum signal states per stock for three strategies (explosive, swing, positional). Each strategy has a 0-100 composite score (weights: EMA structure 0.40, price position 0.25, RSI momentum 0.20, MACD confirmation 0.15) and per-signal states: 1=Bearish, 2=Weak, 3=Neutral, 4=Bullish, 5=Very Bullish. Signals include EMA 6/10, EMA 10/21, weekly EMA 10/21 crossovers, RSI momentum, MACD confirmation and price-vs-EMA positions.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => ['type' => 'string', 'description' => 'Return only this stock'],
                        'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, defaults to today'],
                        'strategy' => ['type' => 'string', 'enum' => ['explosive', 'swing', 'positional'], 'description' => 'Return only this strategy; enables min_score filtering and sorts by its score'],
                        'min_score' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100, 'description' => 'Requires strategy'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50],
                        'include_metadata' => ['type' => 'boolean', 'default' => false, 'description' => 'Include full signal descriptions and per-state explanations'],
                    ],
                ],
            ],
            [
                'name' => 'get_fipi_lipi_sector_flows',
                'description' => 'Foreign (FIPI) and local (LIPI) investor buying/selling flows at sector level for a date range. ALL VALUES ARE IN USD. Grouped by sector with per-investor-type rows (view=by_sector) or by investor type with per-sector rows (view=by_investor). net_buy_sell positive means net buying.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'end_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'view' => ['type' => 'string', 'enum' => ['by_sector', 'by_investor'], 'default' => 'by_sector'],
                        'sector_name' => ['type' => 'string', 'description' => 'Case-insensitive substring filter'],
                        'investor_type' => ['type' => 'string', 'description' => 'Case-insensitive substring filter'],
                    ],
                    'required' => ['start_date', 'end_date'],
                ],
            ],
            [
                'name' => 'get_fipi_lipi_market_flows',
                'description' => 'Foreign (FIPI) and local (LIPI) investor buying/selling flows by market type (regular, futures etc.) for a date range. ALL VALUES ARE IN PKR — do not compare directly with get_fipi_lipi_sector_flows, which is in USD. Grouped by market type (view=by_market) or investor type (view=by_investor).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'end_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'view' => ['type' => 'string', 'enum' => ['by_market', 'by_investor'], 'default' => 'by_market'],
                        'market_type' => ['type' => 'string', 'description' => 'Case-insensitive substring filter'],
                        'investor_type' => ['type' => 'string', 'description' => 'Case-insensitive substring filter'],
                    ],
                    'required' => ['start_date', 'end_date'],
                ],
            ],
            [
                'name' => 'get_uin_settlement',
                'description' => 'UIN settlement concentration for one stock over a date range: daily trade volume/value vs UIN-settled volume/value and percentages, with period summary (high UIN percentage suggests concentrated accumulation or distribution). Call without symbol to list stocks that have UIN data.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => ['type' => 'string'],
                        'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, defaults to 90 days before end_date'],
                        'end_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, defaults to today'],
                        'search' => ['type' => 'string', 'description' => 'Only without symbol: filter the stock list'],
                    ],
                ],
            ],
            [
                'name' => 'list_journal_entries',
                'description' => "Read the signed-in user's own trading journal entries, newest first by default. Filter by text, tags (stock/index symbols or labels) and date range. Returns total_matches plus up to limit entries with id, content, tags and created_at (UTC).",
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'search' => ['type' => 'string', 'description' => 'Case-insensitive text contained in the entry'],
                        'tags' => self::JOURNAL_TAGS,
                        'tag_match' => ['type' => 'string', 'enum' => ['any', 'all'], 'default' => 'any', 'description' => 'any = entry has at least one of the tags; all = entry has every tag'],
                        'start_date' => self::JOURNAL_DATE,
                        'end_date' => self::JOURNAL_DATE,
                        'order' => ['type' => 'string', 'enum' => ['desc', 'asc'], 'default' => 'desc'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => JournalService::MAX_LIMIT, 'default' => 50],
                    ],
                ],
            ],
            [
                'name' => 'create_journal_entry',
                'description' => "Add an entry to the user's trading journal (a trade, decision, or market observation). Only call this when the user asks you to record something. Tag it with the relevant PSX symbols.",
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'content' => ['type' => 'string', 'description' => 'Entry text, written as the user would'],
                        'tags' => self::JOURNAL_TAGS,
                    ],
                    'required' => ['content'],
                ],
            ],
            [
                'name' => 'update_journal_entry',
                'description' => "Edit one of the user's journal entries by id. Fields left out are unchanged; tags, when given, replace the existing tag list.",
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'description' => 'Entry id from list_journal_entries'],
                        'content' => ['type' => 'string'],
                        'tags' => self::JOURNAL_TAGS,
                    ],
                    'required' => ['id'],
                ],
            ],
            [
                'name' => 'delete_journal_entry',
                'description' => "Permanently delete one of the user's journal entries by id. Confirm with the user before calling.",
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'description' => 'Entry id from list_journal_entries'],
                    ],
                    'required' => ['id'],
                ],
            ],
            [
                'name' => 'list_journal_tags',
                'description' => "Distinct tags used in the user's journal with how many entries carry each, most used first. Use it to discover valid values for list_journal_entries tags.",
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
            ],
            [
                'name' => 'list_journal_insights',
                'description' => 'AI insights the user previously generated from their journal in the Investfolio app (question and answer), newest first.',
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                    ],
                ],
            ],
            [
                'name' => 'get_sector_learning',
                'description' => 'LEARNING on how a PSX sector works, curated by the user from expert talks, videos and notes: characteristics, business model, revenue/cost/demand drivers, debt and interest-rate sensitivity, macro factors, regulation, risks and valuation, grouped by topic. Notes are general cause-and-effect rules that cite their source; they never state current levels (debt, margins, ratios). Apply them to current numbers from the financial tools. Also lists companies in the sector that have their own notes, plus the sector\'s research from the last ' . self::RESEARCH_MAX_AGE_DAYS . ' days. Use it for any sector question.',
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'sector' => ['type' => 'string', 'description' => 'Sector name (case-insensitive, substring ok) or sector UUID'],
                        'topic' => self::KNOWLEDGE_TOPIC,
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 300, 'default' => 100],
                    ],
                    'required' => ['sector'],
                ],
            ],
            [
                'name' => 'get_company_learning',
                'description' => "LEARNING on how one PSX company's business is structured (what it sells, its inputs, how it earns, what it depends on, risks), grouped by topic, plus its sector's learning for context and the company's research from the last " . self::RESEARCH_MAX_AGE_DAYS . " days. Use it for any question about a stock. Notes cite their source and never state current levels such as debt, margins or ratios; get those from get_financial_statements.",
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => ['type' => 'string', 'description' => 'PSX ticker symbol, e.g. LUCK'],
                        'topic' => self::KNOWLEDGE_TOPIC,
                        'include_sector' => ['type' => 'boolean', 'default' => true, 'description' => "Also return the company's sector-level notes"],
                    ],
                    'required' => ['symbol'],
                ],
            ],
            [
                'name' => 'search_learning',
                'description' => 'Search all LEARNING notes (how PSX works, investing and trading concepts, how the economy, policy, geopolitics and commodity prices reach companies, how commodity markets such as gold, silver and oil work, sector and company dynamics) by keywords, e.g. "interest rates", "coal prices margins", "circular debt", "Hormuz". Combine with filters, or call with filters only to list the latest notes (e.g. scope=psx for how the exchange works, scope=market with topic=commodity for commodity transmission, scope=commodity with commodity=gold for how the gold market itself works). Ranked by relevance.',
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Keywords (English); supports "quoted phrases", OR and -exclusions'],
                        'scope' => ['type' => 'string', 'enum' => self::KNOWLEDGE_SCOPES, 'description' => 'psx = how the exchange works; market = economy, policy, geopolitics, how commodity prices reach Pakistan, and general investing/trading knowledge; commodity = how a commodity market itself works as an asset (what moves gold, silver, oil prices, how to trade them); sector; company'],
                        'commodity' => ['type' => 'string', 'enum' => self::KNOWLEDGE_COMMODITIES, 'description' => 'Notes about this commodity market (scope commodity)'],
                        'sector' => ['type' => 'string', 'description' => 'Sector name or UUID'],
                        'symbol' => ['type' => 'string', 'description' => 'PSX ticker symbol'],
                        'topic' => self::KNOWLEDGE_TOPIC,
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
                    ],
                ],
            ],
            [
                'name' => 'get_research',
                'description' => 'RESEARCH: time-sensitive views from the last ' . self::RESEARCH_MAX_AGE_DAYS . ' days, newest first. Use it whenever expectations, targets or the current situation of a stock, sector, the economy or a commodity matter. (1) Broker/analyst EXPECTATIONS for upcoming results: earnings, margin and revenue direction (up/down/flat vs the comparable period), expected EPS, target price, rating and reasoning. (2) Current-state statements from expert talks (broker_name "Talk / recording"), e.g. a company\'s relative debt or margin position, valid as of report_date. Neither is a reported result (use get_financial_statements / get_earnings_growth for actuals). A company\'s entries are removed once it announces results after the report date. Every entry has report_date (when the report was published, or when the talk was received), received_at (PKT timestamp it was added) and age_days; always say how recent each item is and prefer newer ones when they conflict. Each entry has level company, sector or market; market entries are economy- and market-wide views (policy rate path, inflation, PKR, IMF/budget, commodity prices, geopolitical scenarios, KSE-100 targets) and expire by age. Filter by symbol, sector, market and since; without filters returns the latest of every level, so "what news do we have on X recently" = symbol + since.',
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'symbol' => ['type' => 'string', 'description' => 'PSX ticker symbol'],
                        'sector' => ['type' => 'string', 'description' => 'Sector name or UUID; returns sector-level and company outlooks in the sector'],
                        'market' => ['type' => 'boolean', 'description' => 'true = only market-wide outlooks (economy, rates, PKR, commodities, KSE-100)'],
                        'commodity' => ['type' => 'string', 'enum' => self::KNOWLEDGE_COMMODITIES, 'description' => 'Only outlooks and dated statements about this commodity\'s price or market'],
                        'since' => ['type' => 'string', 'description' => 'YYYY-MM-DD; only research with report_date on or after this day'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50],
                    ],
                ],
            ],
            [
                'name' => 'get_source_text',
                'description' => 'The original source behind a learning note or research item (by its source_id): a talk or video transcript, typed notes, an article, a screenshot\'s text or a research report, with title, summary and the full text in pages. Use it to verify what was actually said or to read more context.',
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'source_id' => ['type' => 'integer', 'description' => 'source_id from a learning note or research item'],
                        'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => 'Character offset into the text'],
                        'max_chars' => ['type' => 'integer', 'minimum' => 1000, 'maximum' => self::SOURCE_MAX_CHARS, 'default' => 20000],
                    ],
                    'required' => ['source_id'],
                ],
            ],
        ];
    }

    private function listStocks(array $args): array
    {
        return $this->unwrap(app(StockController::class)->getAllStocks($this->request($this->only($args, ['search', 'limit']))));
    }

    private function getStock(array $args): array
    {
        $symbol = $this->requireString($args, 'symbol');

        return $this->unwrap(app(StockController::class)->getStockDetailsBySymbol($this->request([]), strtoupper($symbol)));
    }

    private function listSectors(array $args): array
    {
        $includes = [];
        if (!empty($args['include_pe'])) {
            $includes[] = 'pe';
        }
        if (!empty($args['include_market_cap'])) {
            $includes[] = 'market_cap';
        }
        $query = $includes ? ['includes' => implode(',', $includes)] : [];
        if (!empty($args['date'])) {
            $query['date'] = $args['date'];
        }

        return $this->unwrap(app(SectorController::class)->getAllSectors($this->request($query)));
    }

    private function getSectorStocks(array $args): array
    {
        $sectorId = $this->resolveSectorId($this->requireString($args, 'sector'));

        return $this->unwrap(app(SectorController::class)->getSectorStocks($this->request([]), $sectorId));
    }

    private function listIndices(array $args): array
    {
        return $this->unwrap(app(IndexController::class)->getIndices($this->request([])));
    }

    private function getIndexConstituents(array $args): array
    {
        $symbol = $this->requireString($args, 'index_symbol');

        return $this->unwrap(app(IndexController::class)->getIndexStocksBySymbol($this->request($this->only($args, ['limit'])), strtoupper($symbol)));
    }

    private function getFinancialStatements(array $args): array
    {
        $symbol = strtoupper($this->requireString($args, 'symbol'));
        $periodType = strtoupper($this->requireString($args, 'period_type'));
        if (!in_array($periodType, ['QUARTERLY', 'ANNUAL'], true)) {
            throw new McpToolException("period_type must be 'quarterly' or 'annual'");
        }

        return $this->unwrap(app(FinancialController::class)->getFinancialData($symbol, $this->request(['type' => $periodType])));
    }

    private function getEarningsGrowth(array $args): array
    {
        $data = $this->unwrap(app(RecentEarningsController::class)->getRecentEarnings($this->request([])));
        $rows = $data['data'] ?? [];

        if (!empty($args['symbol'])) {
            $symbol = strtoupper(trim($args['symbol']));
            $rows = array_values(array_filter($rows, fn ($r) => strtoupper($r['symbol']) === $symbol));
            if (!$rows) {
                throw new McpToolException("No earnings data for symbol: {$args['symbol']}");
            }
        }
        if (!empty($args['sector'])) {
            $rows = array_values(array_filter($rows, fn ($r) => stripos($r['sector_name'] ?? '', $args['sector']) !== false));
        }

        $sortBy = $args['sort_by'] ?? 'latest_period';
        if (!in_array($sortBy, self::EARNINGS_SORT_FIELDS, true)) {
            throw new McpToolException('sort_by must be one of: ' . implode(', ', self::EARNINGS_SORT_FIELDS));
        }
        usort($rows, function ($a, $b) use ($sortBy) {
            $av = $a[$sortBy] ?? null;
            $bv = $b[$sortBy] ?? null;
            if ($av === null || $bv === null) {
                return ($av === null) <=> ($bv === null);
            }

            return $bv <=> $av;
        });

        $limit = $this->limit($args, 50, 200);
        $total = count($rows);

        return [
            'total_matches' => $total,
            'sorted_by' => $sortBy,
            'data' => array_slice($rows, 0, $limit),
        ];
    }

    private function getSectorFundamentals(array $args): array
    {
        if (empty($args['sector'])) {
            $sectors = DB::table('sector_data_points as p')
                ->join('sectors as s', 's.id', '=', 'p.sector_id')
                ->groupBy('s.id', 's.name')
                ->orderBy('s.name')
                ->get(['s.id', 's.name', DB::raw('count(*) as data_points')]);

            return ['sectors_with_data' => $sectors->all()];
        }

        $sectorId = $this->resolveSectorId($this->requireString($args, 'sector'));
        $filters = $args['filters'] ?? [];
        if (!is_array($filters) || array_filter($filters, fn ($v, $k) => !is_string($k) || !is_string($v), ARRAY_FILTER_USE_BOTH)) {
            throw new McpToolException('filters must be an object of dimension → value strings');
        }
        $start = $this->sectorMonthArg($args, 'start_month');
        $end = $this->sectorMonthArg($args, 'end_month');

        $controller = app(SectorFundamentalsController::class);
        $parameters = $this->unwrap($controller->getParameters($sectorId))['parameters'] ?? [];
        $dimensions = [];
        foreach ($parameters as $parameter) {
            $dimensions[$parameter['api_param_name']] = array_values(array_filter(
                array_column($parameter['values'], 'api_value'),
                fn ($v) => $v !== 'all'
            ));
        }
        if ($unknown = array_diff(array_map('strtolower', array_keys($filters)), array_keys($dimensions))) {
            throw new McpToolException('Unknown dimension(s): ' . implode(', ', $unknown) . '. Available: ' . implode(', ', array_keys($dimensions)));
        }

        // Full history is read so MoM/YoY/FYTD stay available when the returned window is short.
        $data = $this->unwrap($controller->getData($this->request(['filters' => $filters, 'include_totals' => 1]), $sectorId));

        $labels = $data['periods'] ?? [];
        if ($start !== null || $end !== null) {
            $window = array_values(array_filter($labels, function ($label) use ($start, $end) {
                $index = $this->sectorMonthIndex($label);

                return $index !== null && ($start === null || $index >= $start) && ($end === null || $index <= $end);
            }));
        } else {
            $window = array_slice($labels, -min(max((int) ($args['months'] ?? self::SECTOR_DATA_MONTHS), 1), 60));
        }

        $rows = [];
        foreach ($data['data'] ?? [] as $row) {
            $values = array_map(fn ($p) => $p['value'], $row['periods']);
            $windowValues = array_intersect_key($values, array_flip($window));
            if (array_filter($windowValues, fn ($v) => $v !== null) === []) {
                continue;
            }
            $rows[] = [
                'dimensions' => $row['dimensions'],
                'latest' => $this->sectorRowStats($values),
                'values' => $windowValues,
            ];
        }
        usort($rows, fn ($a, $b) => ($b['latest']['value'] ?? -INF) <=> ($a['latest']['value'] ?? -INF));
        $limit = $this->limit($args, 50, 300);

        return [
            'sector' => $data['sector']['name'] ?? null,
            'dimensions' => $dimensions,
            'filters_applied' => $data['filters_applied'] ?? [],
            'fiscal_year' => 'July-June',
            'periods' => $window,
            'latest_period_in_data' => end($labels) ?: null,
            'total_rows' => count($rows),
            'returned' => min($limit, count($rows)),
            'rows' => array_slice($rows, 0, $limit),
        ];
    }

    private function sectorRowStats(array $values): array
    {
        $byMonth = [];
        foreach ($values as $label => $value) {
            $index = $this->sectorMonthIndex((string) $label);
            if ($index !== null && $value !== null) {
                $byMonth[$index] = $value;
            }
        }
        if ($byMonth === []) {
            return ['period' => null, 'value' => null];
        }

        $latest = max(array_keys($byMonth));
        $fyStart = $latest - (($latest % 12) + 1 - self::PKT_FISCAL_YEAR_START_MONTH + 12) % 12;
        $fytd = $this->sumMonths($byMonth, $fyStart, $latest);
        $fytdPrior = $this->sumMonths($byMonth, $fyStart - 12, $latest - 12);

        return [
            'period' => \DateTime::createFromFormat('!Y-n', intdiv($latest, 12) . '-' . ($latest % 12 + 1))->format('M-y'),
            'value' => $byMonth[$latest],
            'mom_pct' => $this->pctChange($byMonth[$latest], $byMonth[$latest - 1] ?? null),
            'yoy_pct' => $this->pctChange($byMonth[$latest], $byMonth[$latest - 12] ?? null),
            'fytd' => $fytd,
            'fytd_prior_year' => $fytdPrior,
            'fytd_yoy_pct' => $this->pctChange($fytd, $fytdPrior),
        ];
    }

    private function sumMonths(array $byMonth, int $from, int $to): ?float
    {
        $sum = 0.0;
        for ($i = $from; $i <= $to; $i++) {
            if (!isset($byMonth[$i])) {
                return null;
            }
            $sum += $byMonth[$i];
        }

        return $sum;
    }

    private function pctChange(?float $current, ?float $previous): ?float
    {
        if ($current === null || $previous === null || $previous == 0.0) {
            return null;
        }

        return round(($current - $previous) / abs($previous) * 100, 1);
    }

    private function sectorMonthArg(array $args, string $key): ?int
    {
        if (empty($args[$key])) {
            return null;
        }
        $index = $this->sectorMonthIndex((string) $args[$key]);
        if ($index === null) {
            throw new McpToolException("{$key} must be Mon-YY, e.g. Jul-25");
        }

        return $index;
    }

    private function sectorMonthIndex(string $label): ?int
    {
        if (!preg_match('/^[A-Za-z]{3}-\d{2}$/', $label)) {
            return null;
        }
        $date = \DateTime::createFromFormat('!M-y', $label);

        return $date ? (int) $date->format('Y') * 12 + (int) $date->format('n') - 1 : null;
    }

    private function getPriceHistory(array $args): array
    {
        $stock = $this->resolveStock($this->requireString($args, 'symbol'));
        $limit = $this->limit($args, 250, 1000);

        $query = DB::table('stock_prices')
            ->where('stock_id', $stock->id)
            ->orderByDesc('date')
            ->limit($limit);
        if (!empty($args['start_date'])) {
            $query->where('date', '>=', $args['start_date']);
        }
        if (!empty($args['end_date'])) {
            $query->where('date', '<=', $args['end_date']);
        }

        $rows = $query->get(['date', 'open', 'high', 'low', 'close', 'volume', 'change'])
            ->reverse()
            ->values();

        return [
            'symbol' => $stock->symbol,
            'company_name' => $stock->description,
            'currency' => 'PKR',
            'last_trading_date' => DB::table('stock_prices')->max('date'),
            'total_records' => $rows->count(),
            'data' => $rows,
        ];
    }

    private function getIndicators(array $args): array
    {
        $stock = $this->resolveStock($this->requireString($args, 'symbol'));
        $timeframes = $args['timeframes'] ?? array_keys(self::INDICATOR_TIMEFRAMES);

        $result = [];
        foreach ($timeframes as $timeframe) {
            $aliases = self::INDICATOR_TIMEFRAMES[$timeframe] ?? null;
            if ($aliases === null) {
                throw new McpToolException("Invalid timeframe '{$timeframe}'; use 1D, 1W or 1M");
            }
            $row = DB::table('stock_indicators')
                ->where('stock_id', $stock->id)
                ->whereIn('timeframe', $aliases)
                ->when(!empty($args['date']), fn ($q) => $q->where('date', '<=', $args['date']))
                ->orderByDesc('date')
                ->first(['date', 'data']);
            $result[$timeframe] = $row
                ? ['date' => $row->date, 'values' => json_decode($row->data, true)]
                : null;
        }

        return [
            'symbol' => $stock->symbol,
            'company_name' => $stock->description,
            'indicators' => $result,
        ];
    }

    private function getSignals(array $args): array
    {
        if (isset($args['min_score']) && empty($args['strategy'])) {
            throw new McpToolException('min_score requires strategy');
        }

        $data = $this->unwrap(app(StocksMomentumController::class)->getStockSignals($this->request($this->only($args, ['date']))));
        $rows = $data['data'] ?? [];

        if (!empty($args['symbol'])) {
            $symbol = strtoupper(trim($args['symbol']));
            $rows = array_values(array_filter($rows, fn ($r) => strtoupper($r['symbol']) === $symbol));
        }

        $strategy = $args['strategy'] ?? null;
        if ($strategy !== null) {
            if (!in_array($strategy, ['explosive', 'swing', 'positional'], true)) {
                throw new McpToolException("strategy must be 'explosive', 'swing' or 'positional'");
            }
            $minScore = (float) ($args['min_score'] ?? 0);
            $filtered = [];
            foreach ($rows as $row) {
                $strategyData = $row['strategies'][$strategy] ?? null;
                if ($strategyData === null || ($strategyData['score'] ?? 0) < $minScore) {
                    continue;
                }
                $row['strategies'] = [$strategy => $strategyData];
                $filtered[] = $row;
            }
            usort($filtered, fn ($a, $b) => ($b['strategies'][$strategy]['score'] ?? 0) <=> ($a['strategies'][$strategy]['score'] ?? 0));
            $rows = $filtered;
        }

        $limit = $this->limit($args, 50, 200);
        $result = [
            'date' => $data['date'] ?? null,
            'resolved_dates' => $data['resolved_dates'] ?? null,
            'total_matches' => count($rows),
            'data' => array_slice($rows, 0, $limit),
        ];
        if (!empty($args['include_metadata'])) {
            $result['metadata'] = $data['metadata'] ?? null;
        }

        return $result;
    }

    private function getFipiLipiSectorFlows(array $args): array
    {
        $view = $args['view'] ?? 'by_sector';
        $query = $this->only($args, ['start_date', 'end_date', 'sector_name', 'investor_type']);

        if ($view === 'by_sector') {
            $data = $this->unwrap(app(FIPILIPITradingController::class)->getSectorView($this->request($query)));
            $data = $this->filterFlows($data, 'sector_tables', 'sector_name', $args['sector_name'] ?? null, 'investor_rows', 'investor_type', $args['investor_type'] ?? null, 'sector_total');
        } elseif ($view === 'by_investor') {
            $data = $this->unwrap(app(FIPILIPITradingController::class)->getInvestorView($this->request($query)));
            $data = $this->filterFlows($data, 'investor_tables', 'investor_type', $args['investor_type'] ?? null, 'sector_rows', 'sector_name', $args['sector_name'] ?? null, 'investor_total');
        } else {
            throw new McpToolException("view must be 'by_sector' or 'by_investor'");
        }

        return ['currency' => 'USD'] + $data;
    }

    private function getFipiLipiMarketFlows(array $args): array
    {
        $view = $args['view'] ?? 'by_market';
        $query = $this->only($args, ['start_date', 'end_date', 'market_type', 'investor_type']);

        if ($view === 'by_market') {
            $data = $this->unwrap(app(FIPILIPIMarketController::class)->getMarketTypeView($this->request($query)));
            $data = $this->filterFlows($data, 'market_tables', 'market_type', $args['market_type'] ?? null, 'investor_rows', 'investor_type', $args['investor_type'] ?? null, 'market_total');
        } elseif ($view === 'by_investor') {
            $data = $this->unwrap(app(FIPILIPIMarketController::class)->getInvestorView($this->request($query)));
            $data = $this->filterFlows($data, 'investor_tables', 'investor_type', $args['investor_type'] ?? null, 'market_rows', 'market_type', $args['market_type'] ?? null, 'investor_total');
        } else {
            throw new McpToolException("view must be 'by_market' or 'by_investor'");
        }

        return ['currency' => 'PKR'] + $data;
    }

    private function getUinSettlement(array $args): array
    {
        if (empty($args['symbol'])) {
            return $this->unwrap(app(UinSettlementController::class)->getStocksWithUinData($this->request($this->only($args, ['search']))));
        }

        $stock = $this->resolveStock($args['symbol']);
        $endDate = $args['end_date'] ?? now()->toDateString();
        $startDate = $args['start_date'] ?? \Carbon\Carbon::parse($endDate)->subDays(90)->toDateString();

        return $this->unwrap(app(UinSettlementController::class)->getUinSettlementAnalysis($this->request([
            'stock_id' => $stock->id,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ])));
    }

    private function listJournalEntries(array $args): array
    {
        $filters = $this->only($args, ['search', 'tags', 'tag_match', 'start_date', 'end_date', 'order']);
        $filters['limit'] = $this->limit($args, 50, JournalService::MAX_LIMIT);
        $result = $this->journal->search($this->user(), $filters);

        return [
            'total_matches' => $result['total'],
            'returned' => $result['entries']->count(),
            'entries' => $result['entries']->map(fn ($entry) => $this->journalEntry($entry))->all(),
        ];
    }

    private function createJournalEntry(array $args): array
    {
        $entry = $this->journal->create($this->user(), $this->only($args, ['content', 'tags']));

        return ['created' => $this->journalEntry($entry)];
    }

    private function updateJournalEntry(array $args): array
    {
        $id = $this->requireString($args, 'id');
        $changes = array_intersect_key($args, array_flip(['content', 'tags']));
        if ($changes === []) {
            throw new McpToolException('Provide content and/or tags to update');
        }

        $entry = $this->journal->update($this->user(), $id, $changes);
        if (!$entry) {
            throw new McpToolException("Journal entry not found: {$id}");
        }

        return ['updated' => $this->journalEntry($entry)];
    }

    private function deleteJournalEntry(array $args): array
    {
        $id = $this->requireString($args, 'id');
        if (!$this->journal->delete($this->user(), $id)) {
            throw new McpToolException("Journal entry not found: {$id}");
        }

        return ['deleted' => $id];
    }

    private function listJournalTags(array $args): array
    {
        return ['tags' => $this->journal->tags($this->user())->all()];
    }

    private function listJournalInsights(array $args): array
    {
        $insights = JournalInsight::where('user_id', $this->user()->id)
            ->orderByDesc('created_at')
            ->limit($this->limit($args, 20, 100))
            ->get(['id', 'prompt', 'response', 'created_at']);

        return ['insights' => $insights->all()];
    }

    private function getLearningAndResearch(array $args): array
    {
        $symbol = $this->optionalString($args, 'symbol') ?? '';
        $sector = $this->optionalString($args, 'sector') ?? '';
        $commodity = $this->knowledgeCommodity($args);
        $query = $this->optionalString($args, 'query') ?? '';
        $focused = $symbol !== '' || $sector !== '' || $commodity !== null;

        $result = [
            'today' => now('Asia/Karachi')->toDateString(),
            'research_window_days' => self::RESEARCH_MAX_AGE_DAYS,
        ];
        if ($symbol !== '') {
            $result['company'] = $this->getCompanyKnowledge(['symbol' => $symbol]);
        } elseif ($sector !== '') {
            $result['sector'] = $this->getSectorKnowledge(['sector' => $sector, 'limit' => 80]);
        }
        if ($commodity !== null) {
            $result['commodity'] = [
                'commodity' => $commodity,
                'learning' => $this->searchKnowledge(['scope' => 'commodity', 'commodity' => $commodity, 'limit' => 50])['notes'],
                'research' => $this->outlooks(fn ($q) => $q->where('o.commodity', $commodity), 15),
            ];
        }
        if ($query !== '') {
            $result['learning_matching_query'] = $this->searchKnowledge(['query' => $query, 'limit' => 25])['notes'];
        } elseif (!$focused) {
            $result['market_learning'] = $this->searchKnowledge(['scope' => 'market', 'limit' => 30])['notes'];
        }
        $result['market_research'] = $this->outlooks(
            fn ($q) => $q->whereNull('o.stock_id')->whereNull('o.sector_id'),
            $focused ? 10 : 25,
        );

        return $result;
    }

    private function getSectorKnowledge(array $args): array
    {
        $sectorId = $this->resolveSectorId($this->requireString($args, 'sector'));
        $topic = $this->knowledgeTopic($args);

        $notes = $this->knowledgeNotes()
            ->where('n.sector_id', $sectorId)
            ->where('n.scope', 'sector')
            ->when($topic, fn ($q) => $q->where('n.topic', $topic))
            ->orderBy('n.topic')
            ->orderByDesc('n.created_at')
            ->limit($this->limit($args, 100, 300))
            ->get();

        $companies = DB::table('learning_notes as n')
            ->join('stocks as s', 's.id', '=', 'n.stock_id')
            ->where('n.sector_id', $sectorId)
            ->groupBy('s.symbol')
            ->orderByRaw('count(*) DESC')
            ->get(['s.symbol', DB::raw('count(*) as notes')]);

        return [
            'sector' => DB::table('sectors')->where('id', $sectorId)->value('name'),
            'note_count' => $notes->count(),
            'notes_by_topic' => $this->groupByTopic($notes),
            'companies_with_notes' => $companies->all(),
            'sector_research' => $this->outlooks(fn ($q) => $q->where('o.sector_id', $sectorId)->whereNull('o.stock_id'), 10),
        ];
    }

    private function getCompanyKnowledge(array $args): array
    {
        $stock = $this->resolveStock($this->requireString($args, 'symbol'));
        $sector = DB::table('stocks as s')
            ->leftJoin('sectors as sec', 'sec.id', '=', 's.sector_id')
            ->where('s.id', $stock->id)
            ->first(['sec.id', 'sec.name']);
        $topic = $this->knowledgeTopic($args);

        $notes = $this->knowledgeNotes()
            ->where('n.stock_id', $stock->id)
            ->when($topic, fn ($q) => $q->where('n.topic', $topic))
            ->orderBy('n.topic')
            ->orderByDesc('n.created_at')
            ->limit(150)
            ->get();

        $result = [
            'symbol' => $stock->symbol,
            'company_name' => $stock->description,
            'sector' => $sector->name ?? null,
            'note_count' => $notes->count(),
            'notes_by_topic' => $this->groupByTopic($notes),
            'research_outlooks' => $this->outlooks(fn ($q) => $q->where('o.stock_id', $stock->id), 10),
        ];

        if (($args['include_sector'] ?? true) && $sector?->id) {
            $sectorNotes = $this->knowledgeNotes()
                ->where('n.sector_id', $sector->id)
                ->where('n.scope', 'sector')
                ->when($topic, fn ($q) => $q->where('n.topic', $topic))
                ->orderBy('n.topic')
                ->orderByDesc('n.created_at')
                ->limit(80)
                ->get();
            $result['sector_notes_by_topic'] = $this->groupByTopic($sectorNotes);
            $result['sector_research'] = $this->outlooks(fn ($q) => $q->where('o.sector_id', $sector->id)->whereNull('o.stock_id'), 5);
        }

        return $result;
    }

    private function searchKnowledge(array $args): array
    {
        $query = $this->optionalString($args, 'query') ?? '';
        $scope = $args['scope'] ?? null;
        if ($scope !== null && !in_array($scope, self::KNOWLEDGE_SCOPES, true)) {
            throw new McpToolException('scope must be one of: ' . implode(', ', self::KNOWLEDGE_SCOPES));
        }
        $topic = $this->knowledgeTopic($args);
        $commodity = $this->knowledgeCommodity($args);
        $sector = $this->optionalString($args, 'sector');
        $symbol = $this->optionalString($args, 'symbol');
        $sectorId = $sector !== null ? $this->resolveSectorId($sector) : null;
        $stockId = $symbol !== null ? $this->resolveStock($symbol)->id : null;
        if ($query === '' && !$scope && !$topic && !$commodity && !$sectorId && !$stockId) {
            throw new McpToolException('Provide query and/or at least one filter (scope, commodity, sector, symbol, topic)');
        }

        $base = $this->knowledgeNotes()
            ->when($scope, fn ($q) => $q->where('n.scope', $scope))
            ->when($topic, fn ($q) => $q->where('n.topic', $topic))
            ->when($commodity, fn ($q) => $q->where('n.commodity', $commodity))
            ->when($sectorId, fn ($q) => $q->where('n.sector_id', $sectorId))
            ->when($stockId, fn ($q) => $q->where('n.stock_id', $stockId));
        $limit = $this->limit($args, 20, 100);

        if ($query === '') {
            $notes = (clone $base)->orderByDesc('n.created_at')->limit($limit)->get();
        } else {
            $notes = (clone $base)
                ->whereRaw("n.search @@ websearch_to_tsquery('english', ?)", [$query])
                ->orderByRaw("ts_rank(n.search, websearch_to_tsquery('english', ?)) DESC", [$query])
                ->limit($limit)
                ->get();
            // Stemmed search misses tokens like "E&P" or tickers inside notes
            if ($notes->isEmpty()) {
                $notes = (clone $base)
                    ->whereRaw('n.note ILIKE ?', ['%' . addcslashes($query, '%_\\') . '%'])
                    ->orderByDesc('n.created_at')
                    ->limit($limit)
                    ->get();
            }
        }

        return [
            'returned' => $notes->count(),
            'notes' => $notes->map(fn ($n) => $this->knowledgeNote($n, true))->all(),
        ];
    }

    private function getResearchOutlooks(array $args): array
    {
        $symbol = $this->optionalString($args, 'symbol');
        $sector = $this->optionalString($args, 'sector');
        $stockId = $symbol !== null ? $this->resolveStock($symbol)->id : null;
        $sectorId = $sector !== null ? $this->resolveSectorId($sector) : null;
        $since = $this->optionalString($args, 'since');
        if ($since !== null && !(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $since, $date)
                && checkdate((int) $date[2], (int) $date[3], (int) $date[1]))) {
            throw new McpToolException('since must be a real date as YYYY-MM-DD');
        }

        $marketOnly = (bool) ($args['market'] ?? false);
        if ($marketOnly && ($stockId || $sectorId)) {
            throw new McpToolException('market cannot be combined with symbol or sector');
        }
        $commodity = $this->knowledgeCommodity($args);

        $outlooks = $this->outlooks(function ($q) use ($stockId, $sectorId, $since, $marketOnly, $commodity) {
            $q->when($stockId, fn ($q) => $q->where('o.stock_id', $stockId))
                ->when($sectorId, fn ($q) => $q->where('o.sector_id', $sectorId))
                ->when($marketOnly, fn ($q) => $q->whereNull('o.stock_id')->whereNull('o.sector_id'))
                ->when($commodity, fn ($q) => $q->where('o.commodity', $commodity))
                ->when($since, fn ($q) => $q->where('o.report_date', '>=', $since));
        }, $this->limit($args, 50, 200));

        return [
            'today' => now('Asia/Karachi')->toDateString(),
            'kind' => 'analyst expectations and dated observations, not reported results',
            'returned' => count($outlooks),
            'outlooks' => $outlooks,
        ];
    }

    private function getKnowledgeSource(array $args): array
    {
        $id = (string) ($args['source_id'] ?? '');
        if (!ctype_digit($id)) {
            throw new McpToolException('source_id must be the number from a knowledge note or research outlook');
        }

        $cutoff = now('Asia/Karachi')->subDays(self::RESEARCH_MAX_AGE_DAYS)->toDateString();
        // A broker report is served only while it still has current research or taught learning notes.
        $row = DB::table('ingest_jobs as j')->where('j.id', (int) $id)->where('j.status', 'done')
            ->where(fn ($q) => $q->where('j.kind', '!=', 'pdf_research')
                ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('learning_notes as n')->whereColumn('n.job_id', 'j.id'))
                ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('research_outlooks as o')
                    ->whereColumn('o.job_id', 'j.id')->where('o.report_date', '>=', $cutoff)))
            ->first(['j.id', 'j.kind', 'j.title', DB::raw("j.payload->>'url' as source_url"), 'j.summary', 'j.created_at', 'j.text']);
        if (!$row) {
            throw new McpToolException("Source not found (a research report goes once its outlooks expire): {$id}");
        }

        $offset = max((int) ($args['offset'] ?? 0), 0);
        $maxChars = min(max((int) ($args['max_chars'] ?? 20000), 1000), self::SOURCE_MAX_CHARS);
        $total = mb_strlen($row->text);
        $result = (array) $row;
        $result['text'] = mb_substr($row->text, $offset, $maxChars);
        $result['total_chars'] = $total;
        $result['offset'] = $offset;
        $result['next_offset'] = $offset + $maxChars < $total ? $offset + $maxChars : null;

        return $result;
    }

    private function knowledgeNotes(): \Illuminate\Database\Query\Builder
    {
        return DB::table('learning_notes as n')
            ->join('ingest_jobs as src', 'src.id', '=', 'n.job_id')
            ->leftJoin('sectors as sec', 'sec.id', '=', 'n.sector_id')
            ->leftJoin('stocks as st', 'st.id', '=', 'n.stock_id')
            ->select([
                'n.scope', 'n.topic', 'n.note', 'n.quote', 'n.created_at', 'n.commodity', 'sec.name as sector', 'st.symbol',
                'n.job_id as source_id', 'src.title as source_title', 'src.kind as source_kind',
                DB::raw("src.payload->>'url' as source_url"),
            ]);
    }

    private function knowledgeNote(object $note, bool $withContext = false): array
    {
        $row = [
            'note' => $note->note,
            'quote' => $note->quote,
            'symbol' => $note->symbol,
            'source' => [
                'source_id' => $note->source_id,
                'title' => $note->source_title,
                'kind' => $note->source_kind,
                'url' => $note->source_url,
                'added' => substr((string) $note->created_at, 0, 10),
            ],
        ];
        if ($withContext) {
            $row = ['scope' => $note->scope, 'topic' => $note->topic, 'sector' => $note->sector, 'commodity' => $note->commodity] + $row;
        }

        return $row;
    }

    private function groupByTopic($notes): array
    {
        return $notes->groupBy('topic')
            ->map(fn ($group) => $group->map(fn ($n) => $this->knowledgeNote($n))->values()->all())
            ->all();
    }

    private function outlooks(callable $filter, int $limit): array
    {
        $query = DB::table('research_outlooks as o')
            ->join('ingest_jobs as src', 'src.id', '=', 'o.job_id')
            ->leftJoin('stocks as st', 'st.id', '=', 'o.stock_id')
            ->leftJoin('sectors as sec', 'sec.id', '=', 'o.sector_id')
            ->where('o.report_date', '>=', now('Asia/Karachi')->subDays(self::RESEARCH_MAX_AGE_DAYS)->toDateString())
            // Same rule as the bot's nightly cleanup: a forecast is over once the company announces results.
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('financial_results as fr')
                ->whereColumn('fr.stock_id', 'o.stock_id')
                ->whereColumn('fr.announcement_date', '>', 'o.report_date'));
        $filter($query);

        return $query->orderByDesc('o.report_date')
            ->orderByDesc('o.created_at')
            ->limit($limit)
            ->get([
                'st.symbol', 'sec.name as sector', 'o.commodity', 'o.period', 'o.earnings_view', 'o.margin_view', 'o.revenue_view',
                'o.expected_eps', 'o.target_price', 'o.rating', 'o.outlook',
                'o.broker_name', 'o.report_date', 'o.created_at as received_at', 'src.title as report_title', 'o.job_id as source_id',
            ])
            ->map(function ($o) {
                $o->level = $o->symbol !== null ? 'company' : ($o->sector !== null ? 'sector' : 'market');
                $o->expected_eps = $o->expected_eps !== null ? (float) $o->expected_eps : null;
                $o->target_price = $o->target_price !== null ? (float) $o->target_price : null;
                $o->received_at = \Carbon\Carbon::parse($o->received_at)->setTimezone('Asia/Karachi')->toIso8601String();
                $o->age_days = (int) \Carbon\Carbon::parse($o->report_date)->diffInDays(now('Asia/Karachi')->startOfDay());

                return (array) $o;
            })
            ->all();
    }

    private function knowledgeTopic(array $args): ?string
    {
        $topic = $args['topic'] ?? null;
        if ($topic !== null && !in_array($topic, self::KNOWLEDGE_TOPICS, true)) {
            throw new McpToolException('topic must be one of: ' . implode(', ', self::KNOWLEDGE_TOPICS));
        }

        return $topic;
    }

    private function knowledgeCommodity(array $args): ?string
    {
        $commodity = $args['commodity'] ?? null;
        if ($commodity !== null && !in_array($commodity, self::KNOWLEDGE_COMMODITIES, true)) {
            throw new McpToolException('commodity must be one of: ' . implode(', ', self::KNOWLEDGE_COMMODITIES));
        }

        return $commodity;
    }

    private function journalEntry(JournalEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'content' => $entry->content,
            'tags' => $entry->tags ?? [],
            'created_at' => $entry->created_at?->toIso8601String(),
            'updated_at' => $entry->updated_at?->toIso8601String(),
        ];
    }

    private function user(): User
    {
        $user = request()->user();
        if (!$user instanceof User) {
            throw new McpToolException('Journal tools require a signed-in MCP connection');
        }

        return $user;
    }

    // Upstream FIPI/LIPI endpoints ignore name filters when served from cache,
    // so filtering is re-applied here and totals recomputed from surviving rows.
    private function filterFlows(array $data, string $tablesKey, string $tableField, ?string $tableFilter, string $rowsKey, string $rowField, ?string $rowFilter, string $totalKey): array
    {
        if ($tableFilter === null && $rowFilter === null) {
            return $data;
        }

        $tables = [];
        $grand = array_fill_keys(self::FLOW_METRICS, 0.0);
        foreach ($data[$tablesKey] ?? [] as $table) {
            if ($tableFilter !== null && stripos((string) ($table[$tableField] ?? ''), $tableFilter) === false) {
                continue;
            }
            $rows = array_values(array_filter(
                $table[$rowsKey] ?? [],
                fn ($r) => $rowFilter === null || stripos((string) ($r[$rowField] ?? ''), $rowFilter) !== false
            ));
            if (!$rows) {
                continue;
            }
            $total = array_fill_keys(self::FLOW_METRICS, 0.0);
            foreach ($rows as $row) {
                foreach (self::FLOW_METRICS as $metric) {
                    $total[$metric] += (float) ($row[$metric] ?? 0);
                }
            }
            $table[$rowsKey] = $rows;
            $table[$totalKey] = $total;
            $tables[] = $table;
            foreach (self::FLOW_METRICS as $metric) {
                $grand[$metric] += $total[$metric];
            }
        }

        $data[$tablesKey] = $tables;
        $data['grand_total'] = $grand;

        return $data;
    }

    private function resolveStock(string $symbol): object
    {
        $stock = DB::table('stocks')
            ->whereRaw('UPPER(symbol) = ?', [strtoupper(trim($symbol))])
            ->first(['id', 'symbol', 'description']);
        if (!$stock) {
            throw new McpToolException("Unknown symbol: {$symbol}");
        }

        return $stock;
    }

    private function resolveSectorId(string $sector): string
    {
        $sector = trim($sector);
        if (Str::isUuid($sector)) {
            return $sector;
        }

        $matches = DB::table('sectors')->whereRaw('name ILIKE ?', ['%' . $sector . '%'])->get(['id', 'name']);
        $exact = $matches->first(fn ($m) => strcasecmp($m->name, $sector) === 0);
        if ($exact) {
            return $exact->id;
        }
        if ($matches->count() === 1) {
            return $matches->first()->id;
        }
        if ($matches->isEmpty()) {
            throw new McpToolException("Unknown sector: {$sector}. Use list_sectors to see available sectors.");
        }
        throw new McpToolException("Ambiguous sector '{$sector}'; matches: " . $matches->pluck('name')->implode(', '));
    }

    private function request(array $params): Request
    {
        return Request::create('/', 'GET', array_filter($params, fn ($v) => $v !== null));
    }

    private function unwrap(JsonResponse $response): array
    {
        $json = $response->getData(true);
        if (!($json['success'] ?? false)) {
            $detail = isset($json['errors']) ? ' (' . json_encode($json['errors']) . ')' : '';

            throw new McpToolException(($json['message'] ?? 'Request failed') . $detail);
        }

        return $json['data'] ?? [];
    }

    private function only(array $args, array $keys): array
    {
        return array_filter(
            array_intersect_key($args, array_flip($keys)),
            fn ($v) => $v !== null && $v !== ''
        );
    }

    private function requireString(array $args, string $key): string
    {
        $value = $args[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new McpToolException("Missing required argument: {$key}");
        }

        return trim($value);
    }

    private function optionalString(array $args, string $key): ?string
    {
        $value = $args[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new McpToolException("{$key} must be a string");
        }

        return trim($value) === '' ? null : trim($value);
    }

    private function limit(array $args, int $default, int $max): int
    {
        return min(max((int) ($args['limit'] ?? $default), 1), $max);
    }
}
