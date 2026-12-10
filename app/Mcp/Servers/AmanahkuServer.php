<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Mcp\Tools\ArchiveCardTool;
use App\Mcp\Tools\AssignTaskTool;
use App\Mcp\Tools\ConfirmWriteTool;
use App\Mcp\Tools\CreateCardTool;
use App\Mcp\Tools\CreateCompanyInviteTool;
use App\Mcp\Tools\CreateExternalTotEventTool;
use App\Mcp\Tools\LeaveCalendarTool;
use App\Mcp\Tools\MoveCardTool;
use App\Mcp\Tools\RestoreCardTool;
use App\Mcp\Tools\SaveTimesheetDraftTool;
use App\Mcp\Tools\TimesheetOptionsTool;
use App\Mcp\Tools\TimesheetWeekTool;
use App\Mcp\Tools\TotSessionsTool;
use App\Mcp\Tools\UpdateCardTool;
use App\Mcp\Tools\WorkItemsTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * MCP server over AmanahKu: timesheets, the work board, and TOT sessions.
 * Every tool runs behind the same bearer-token stack as the REST API
 * (routes/ai.php: auth:sanctum + api.tenant), so it only ever sees the one
 * tenant the caller's token is bound to, and each tool checks its own scope
 * before doing anything.
 *
 * Reads are direct: TimesheetWeekTool, TimesheetOptionsTool, WorkItemsTool,
 * TotSessionsTool and LeaveCalendarTool return data straight away, gated by
 * timesheets:read / board:read / tot:read / leave:read.
 *
 * Writes are two-step. Every other tool except ConfirmWriteTool is a PREVIEW:
 * it validates and authorizes a change, describes exactly what would happen,
 * and returns a confirm_token — it writes nothing. ConfirmWriteTool is the
 * only tool that actually changes anything, and only when handed a token a
 * preview tool just returned. Writes are gated by board:write, timesheets:write
 * or tot:write, separate from the read scopes above.
 */
#[Name('Amanahku Server')]
#[Version('0.2.0')]
#[Instructions(<<<'MARKDOWN'
    This server gives access to one AmanahKu tenant's HR data: weekly timesheets,
    work board (kanban) cards, and TOT (Transfer of Training) sessions.

    READS are direct and require their own scope (timesheets:read, board:read,
    tot:read, leave:read), refusing with a clear message naming the scope if
    missing. A privileged caller (management or HR role) sees the whole tenant.
    Everyone else sees only their own timesheet, their own leave calendar, and
    only board cards assigned to them or unassigned. TOT sessions are
    company-wide and are never narrowed by role.

    Timesheets are board-first: a row is a board card (work_item_id), not a typed
    category/project pair — the card carries its own effort type and project,
    chosen once on the board. Start drafting a week by calling timesheet_week for
    your own week: when it's your own week, the response carries `suggested`, the
    same cards the timesheet screen itself would prefill, one per card per day it
    was worked. Pick from those rather than inventing a work_item_id.
    save_timesheet_draft then takes work_item_id + percentage (+ optional
    sub_pillar_id/description) per row and derives category and project from the
    card server-side; a card without its effort type set on the board yet is
    refused with a message pointing there. Every card in `suggested` is a line the
    timesheet screen prefills for that day. One with `category_id: null` blocks
    Submit on the screen until it is logged or struck off; one with a category
    does not block, but still clutters the day. Log a card that was worked with a
    percentage; strike off one that was not with save_timesheet_draft's `dismiss`
    (the screen's ×, restorable there).
    timesheet_options is reference/lookup data only now (category and project
    names, for reading a report, or for the timesheet_category_id you pass to
    create_card/update_card when a card needs its effort type set) — it is not
    where a timesheet row's fields come from any more.

    Before drafting or filling timesheet days, call leave_calendar for those
    dates (up to 62 days a call). Per day it gives working_day, capacity (100,
    50 on a half day such as the first Saturday, 0 on a day off or public
    holiday), the holiday name, any leave (type, portion full/am/pm, status) and
    work_percent: the share of the day still open for work once holidays and
    approved leave are taken out. Never log more than work_percent on a day; 0
    means log nothing that day. Only approved leave is listed by default;
    include_pending: true also lists leave still awaiting a decision (status
    submitted or verified), which never lowers work_percent, so ask the user
    before logging work on such a day. Management and HR may pass employee to
    read someone else's calendar.

    WRITES are always two steps, and require their own scope (board:write,
    timesheets:write, tot:write) — separate from the read scopes:

      1. Call the preview tool for the change you want (create_card, update_card,
         move_card, archive_card, restore_card, assign_task,
         save_timesheet_draft, create_external_tot_event). It validates and
         authorizes the change and returns {summary, changes, confirm_token}.
         NOTHING IS WRITTEN by a preview tool.
      2. Show the summary and changes to the user in plain language and WAIT for
         their explicit approval. Do not assume approval, and do not call
         confirm_write on your own initiative.
      3. Only after the user approves, call confirm_write with that confirm_token
         to actually apply the change. A token is single-use and expires after
         10 minutes; if it expires, run the preview again.

    save_timesheet_draft only ever merges into a draft week — a day you don't
    mention keeps whatever is already saved, and a submitted week is refused.
    assign_task names its assignee by nickname — `employee: "Nabil"` — since there
    is no staff directory to look an id up in. An unmatched or ambiguous name comes
    back as an error listing the candidates and their ids; pass employee_id only to
    settle that. assign_task and its confirm step WILL email and in-app notify the
    assignee; the preview says so plainly. create_card, assign_task and update_card
    all name card participants the same way — `participants: ["Nabil"]` — and
    confirming also emails anyone newly added. Put people on a card when creating
    or assigning it; do not leave them out and hope to add them later.
    work-items-tool lists each card's current participants by name. update_card's
    participants replaces that whole list, so start from it and add or remove
    names; sending only the new name takes everyone else off the card.
    create_external_tot_event posts onto the Events
    screen (External TOT is no longer a screen of its own) and always requires a
    host, since the host is what marks an event External rather than internal. It
    never tags anyone, on any run, so it never sends a "you're required to
    attend" email.

    The one exception to the two-step rule is create_company_invite: a director
    or HR calls it once, with invites:write, and gets back a self-serve signup
    link (one use, 7 days) for a brand-new company. No confirm_write needed.
    MARKDOWN
)]
class AmanahkuServer extends Server
{
    protected array $tools = [
        TimesheetWeekTool::class,
        TimesheetOptionsTool::class,
        WorkItemsTool::class,
        TotSessionsTool::class,
        LeaveCalendarTool::class,
        CreateCardTool::class,
        UpdateCardTool::class,
        MoveCardTool::class,
        ArchiveCardTool::class,
        RestoreCardTool::class,
        AssignTaskTool::class,
        SaveTimesheetDraftTool::class,
        CreateExternalTotEventTool::class,
        CreateCompanyInviteTool::class,
        ConfirmWriteTool::class,
    ];

    protected array $resources = [
        //
    ];

    protected array $prompts = [
        //
    ];
}
