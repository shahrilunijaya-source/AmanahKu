<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\WorkItem;
use App\Support\ApiCaller;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Board cards (work items). Privileged callers (management|hr) see the whole
 * tenant's board; everyone else sees cards assigned to them, unassigned, or ones
 * they participate in — the same membership BoardSuggestions::cardsFor() lets
 * them log time against, so every card save_timesheet_draft would accept is
 * findable here (with its id, which that tool needs) rather than only via the
 * week's suggestions.
 */
#[IsReadOnly]
#[Description('Search the board for work item cards (id, title, status, priority, labels, due date, assignee, participants, project, subtasks). participants lists the other active staff on the card by name; update_card\'s participants replaces that whole list, so start from it. Each card carries its subtasks as {id, title, status todo|done}; tick one with move_card. The id is the work_item_id save_timesheet_draft takes. Privileged callers (management/HR) see the whole board; everyone else sees cards assigned to them, unassigned, or ones they participate in.')]
class WorkItemsTool extends Tool
{
    public function handle(Request $request): Response
    {
        $httpRequest = request();

        if (! ApiCaller::can($httpRequest, 'board:read')) {
            return Response::error('This token lacks the board:read scope.');
        }

        $args = $request->validate([
            'status' => ['sometimes', 'string', 'in:todo,prog,review,done'],
            'assignee' => ['sometimes', 'string'],
            'project' => ['sometimes', 'string'],
            'include_archived' => ['sometimes', 'boolean'],
        ]);

        $query = WorkItem::query()->with([
            'employee:id,name', 'projectRef:id,code,name', 'children:id,parent_id,title,status,sort_order',
            // Active staff only: the same set update_card keeps, so the list can go straight back to it.
            'participants' => fn ($q) => $q->active()->orderBy('name'),
        ]);

        if (! ($args['include_archived'] ?? false)) {
            $query->whereNull('archived_at');
        }

        if (isset($args['status'])) {
            $query->where('status', $args['status']);
        }

        if (isset($args['assignee'])) {
            $query->whereHas('employee', fn ($q) => $q->where('name', 'like', '%'.$args['assignee'].'%'));
        }

        if (isset($args['project'])) {
            $query->whereHas('projectRef', fn ($q) => $q->where('code', 'like', '%'.$args['project'].'%')
                ->orWhere('name', 'like', '%'.$args['project'].'%'));
        }

        if (! ApiCaller::isPrivileged($httpRequest)) {
            $employee = ApiCaller::employee($httpRequest);
            $employeeId = $employee?->id;
            $query->where(fn ($q) => $q->where('employee_id', $employeeId)
                ->orWhereNull('employee_id')
                ->orWhereHas('participants', fn ($p) => $p->where('employees.id', $employeeId)));
        }

        $cards = $query->get()->map($this->cardRow(...));

        return Response::json(['work_items' => $cards]);
    }

    /**
     * @return array{id: int, title: string, status: string, priority: ?string, labels: array<int, string>, due_date: ?string, assignee: ?string, participants: list<string>, project: ?string, subtasks: array<int, array{id: int, title: string, status: string}>}
     */
    private function cardRow(WorkItem $item): array
    {
        return [
            'id' => (int) $item->id,
            'title' => $item->title,
            'status' => $item->status,
            'priority' => $item->priority,
            'labels' => $item->labels ?? [],
            'due_date' => $item->due_at?->toDateString(),
            'assignee' => $item->employee?->name,
            'participants' => $item->participants->pluck('name')->values()->all(),
            'project' => $item->projectRef?->name,
            // Subtasks never list as cards of their own (ParentOnly); this is how a
            // caller learns their ids to tick them with move_card.
            'subtasks' => $item->children->map(fn (WorkItem $c) => ['id' => (int) $c->id, 'title' => $c->title, 'status' => $c->status])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()
                ->enum(['todo', 'prog', 'review', 'done'])
                ->description('Filter to one board column.'),
            'assignee' => $schema->string()
                ->description('Filter to cards whose assignee name contains this fragment.'),
            'project' => $schema->string()
                ->description('Filter to cards whose project code or name contains this fragment.'),
            'include_archived' => $schema->boolean()
                ->description('Include archived cards. Defaults to false.'),
        ];
    }
}
