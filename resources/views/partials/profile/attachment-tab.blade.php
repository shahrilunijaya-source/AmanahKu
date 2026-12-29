{{-- Dokumen tab: the same staff folder as Peti Dokumen (HR/management only, gated by
     $attachmentGate). Expects $p, $documents. Uploads come back to this tab. --}}
@include('partials.documents.folder', [
    'owner' => $p,
    'docs' => $documents->load('uploader')->sortByDesc('created_at')->values(),
    'privileged' => true,
    'viewer' => request()->attributes->get('employee'),
    'reloadUrl' => route('app.screen', 'profile').'?emp='.$p->id.'&tab=attachment',
])
