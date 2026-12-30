export type EvidenceSeverity = {
    severity: string;
    target: number | null;
    fixed: number;
    median: number | null;
    onTarget: number | null;
    open: number;
    overdue: number;
};

export type EvidenceSummary = {
    patches: {
        fixed: number;
        open: number;
        overdue: number;
        onTarget: number | null;
        updates: number;
        severities: EvidenceSeverity[];
    };
    access: {
        members: number;
        twoFactor: number;
        sso: number;
        keys: number;
        ssh: number;
        changes: number;
        reviews: number;
        lastReview: {
            at: string;
            by: string;
            kept: number;
            removed: number;
        } | null;
    };
    changes: {
        total: number;
        byPeople: number;
        deploys: number;
        deploysFailed: number;
    };
    backups: {
        runs: number;
        failed: number;
        restores: number;
        restoresFailed: number;
        covered: number;
        machines: number;
    };
};

export type EvidenceControl = {
    id: string;
    name: string;
    shows: string;
    files: string[];
};

/** What an auditor would ask about, checked against the record for the period. */
export type EvidenceGap =
    | 'overdue'
    | 'twoFactor'
    | 'review'
    | 'backups'
    | 'restores';

export function evidenceGaps(
    summary: EvidenceSummary,
    unprotected: number,
): EvidenceGap[] {
    const { patches, access, backups } = summary;

    return [
        patches.overdue > 0 ? 'overdue' : null,
        unprotected > 0 ? 'twoFactor' : null,
        access.lastReview === null ? 'review' : null,
        backups.covered < backups.machines ? 'backups' : null,
        backups.machines > 0 && backups.restores === 0 ? 'restores' : null,
    ].filter((gap): gap is EvidenceGap => gap !== null);
}

export function day(at: string, timeZone?: string): string {
    return new Date(at).toLocaleDateString(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone,
    });
}
