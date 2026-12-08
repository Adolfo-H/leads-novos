<?php

namespace App\Services\Proposals;

use App\Models\EcProposal;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class ProposalOneDriveV3030
{
    public const COPIED = 'proposal_onedrive_copied_v3030';

    public const FAILED = 'proposal_onedrive_pending_v3030';

    public static function eligible(EcProposal $proposal): bool
    {
        return in_array($proposal->origin, ['new', 'revision'], true)
            && in_array($proposal->status, ['issued', 'sent', 'accepted', 'partially_accepted', 'declined'], true)
            && ! empty($proposal->proposal_numbers) && $proposal->issued_on !== null;
    }

    /** Only official PDFs; verify every original before writing any copy. No mutation of the proposal. */
    public function copy(User $actor, EcProposal $proposal): string
    {
        abort_unless($actor->isCommercialManager(), 403);
        if (! self::eligible($proposal)) {
            throw new RuntimeException('Somente propostas nativas já emitidas podem ser copiadas.');
        }
        if (! config('proposal_onedrive_v3030.enabled')) {
            throw new RuntimeException('Cópia OneDrive não habilitada neste servidor.');
        }
        $docs = $proposal->documents()->whereIn('kind', ['proposal_pdf', 'consolidated_pdf'])->orderBy('id')->get();
        $services = (array) $proposal->service_codes;
        $individual = $docs->where('kind', 'proposal_pdf');
        $actual = $individual->pluck('service')->all();
        if ($services === [] || count($actual) !== count($services) || array_diff($services, $actual) !== [] || $docs->where('kind', 'consolidated_pdf')->count() > 1) {
            throw new RuntimeException('Conjunto de PDFs oficiais incompleto ou ambíguo.');
        }
        $public = (string) $proposal->public_id;
        if (! preg_match('/^[a-f0-9-]{36}$/iD', $public)) {
            throw new RuntimeException('Identificação oficial da proposta inválida.');
        }
        $files = [];
        $totalBytes = 0;
        foreach ($docs as $doc) {
            $path = (string) $doc->storage_path;
            $name = (string) $doc->original_name;
            $sha = strtolower((string) $doc->sha256);
            $size = (int) $doc->bytes;
            $totalBytes += $size;
            if (! str_starts_with($path, 'proposals/'.$public.'/') || str_contains($path, '..') || str_contains($path, '\\') || $size < 1 || $totalBytes > 64 * 1024 * 1024 || $doc->mime !== 'application/pdf') {
                throw new RuntimeException('Documento fora dos limites de cópia de PDFs oficiais.');
            }
            // Check every filename before creating the company folder or writing any PDF.
            ProposalPdfCopyV3030::pdfStem($name);
            $disk = Storage::disk('local');
            if (! $disk->exists($path) || $disk->size($path) !== $size) {
                throw new RuntimeException('Arquivo original não encontrado ou tamanho divergente.');
            }
            $bytes = $disk->get($path);
            if (! is_string($bytes) || strlen($bytes) !== $size || ! str_starts_with($bytes, '%PDF-') || ! hash_equals($sha, hash('sha256', $bytes))) {
                throw new RuntimeException('O SHA-256 do PDF original não conferiu.');
            }
            $files[] = ['name' => $name, 'bytes' => $bytes, 'sha' => $sha];
        }
        $folder = ProposalPdfCopyV3030::folder((string) config('proposal_onedrive_v3030.root'), (string) $proposal->client_name);
        $created = 0;
        $names = [];
        foreach ($files as $file) {
            $result = ProposalPdfCopyV3030::put($folder, $file['name'], $file['bytes'], $file['sha']);
            $created += $result['created'] ? 1 : 0;
            $names[] = $result['file'];
        }
        app(ProposalWorkflow::class)->event($proposal, $actor, self::COPIED, ['folder' => basename($folder), 'files' => $names, 'new_copies' => $created]);

        return 'OneDrive: '.count($names).' PDF(s) conferidos; '.$created.' nova(s) cópia(s).';
    }

    /** A failed external-folder copy never changes issue status, numbers or CRM processing. */
    public function afterIssue(User $actor, EcProposal $proposal): void
    {
        if (! config('proposal_onedrive_v3030.enabled')) {
            return;
        }
        $this->attempt($actor, $proposal);
    }

    public function attempt(User $actor, EcProposal $proposal): string
    {
        try {
            return $this->copy($actor, $proposal);
        } catch (Throwable) {
            // Do not expose filesystem paths, credentials or PDF contents in errors.
            try {
                app(ProposalWorkflow::class)->event($proposal, $actor, self::FAILED, ['message' => 'Cópia pendente. Confira a pasta, permissões e integridade dos PDFs originais.']);
            } catch (Throwable) {
                // The PDF is already issued. An unavailable audit store cannot undo that issuance.
            }

            return 'PDF original preservado. Cópia OneDrive pendente; confira a seção OneDrive e tente novamente.';
        }
    }
}
