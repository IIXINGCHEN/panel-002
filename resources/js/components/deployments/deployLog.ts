/** Reads a deploy's log: what each line is, the parts worth a colour, and the lines nobody needs. */
export type LogTone =
    | 'plain'
    | 'quiet'
    | 'keyword'
    | 'value'
    | 'good'
    | 'warn'
    | 'bad';
export type LogToken = { text: string; tone: LogTone };
/** A `wrap` line is one to read whole, such as an error. */
export type LogLine = {
    kind: 'step' | 'line' | 'more' | 'wrap';
    tokens: LogToken[];
};

// eslint-disable-next-line no-control-regex
const ANSI = /\u001b\[[0-9;?]*[A-Za-z]/g;

/** Docker's own bookkeeping: layer ids, download bars, and the tidying up after a deploy. */
const NOISE = [
    /^\s*$/,
    /^\s*--->/,
    /^(sha256:)?[0-9a-f]{12,64}$/,
    /^Digest: /,
    /^Removing intermediate container/,
    /^[0-9a-f]{12}:? (Pulling fs layer|Waiting|Downloading|Extracting|Verifying Checksum|Download complete|Already exists|Pull complete)/,
    /^\s*\d+\/\d+ \[[=>-]+\]\s+\d+%/,
    /No such container/,
    /^DEPRECATED: The legacy builder|^BuildKit is currently disabled|^environment-variable\.$/,
];

const BAD =
    /\b(errors?|failed|failure|fatal|denied|refused|exception|panic|unhealthy|reset by peer|not found|cannot|killed)\b/i;
const WARN =
    /^\s*(warn(ing)?\b|deprecated\b|npm warn|PHP (Deprecated|Warning))|\[warning\]|^health check attempt/i;
const GOOD = /^(Successfully|health check passed)|✓/;
/** "Network shop_default  Created": the last word is the news. */
const DONE = /^(.*\s)(Created|Started|Pulled|Healthy|Recreated|Built)$/;
const STAMP =
    /^(\[[^\]]*\d{2}:\d{2}[^\]]*\]|\d{4}[-/]\d{2}[-/]\d{2}[T ][\d:.,]+Z?)\s+/;
const NO_ERRORS = /\b(0|no) (errors?|failed|vulnerabilities)\b/i;

const PARTS =
    /("[^"]*"|https?:\/\/\S+|(?<=^|\s)--?[a-z][\w-]*(?:=\S+)?|(?<=^|[\s(])[~.]?\/[\w@./-]+|\b[\w-]+(?:\/[\w.-]+)+(?::[\w.-]+)?|\b[0-9a-f]{12,64}\b|(?<![\w.-])\d+(?:\.\d+)*(?:\/\d+)?\s?(?:[kKMG]i?B|ms|s|%)?(?=$|[\s,.;:)\]]))/;

function tokens(text: string): LogToken[] {
    return text
        .split(new RegExp(PARTS.source, 'g'))
        .filter((part) => part !== undefined && part !== '')
        .map((part): LogToken => {
            if (/^[0-9a-f]{12,64}$/.test(part)) {
                return { text: part.slice(0, 12), tone: 'quiet' };
            }

            return {
                text: part,
                tone: new RegExp(`^${PARTS.source}$`).test(part)
                    ? 'value'
                    : 'plain',
            };
        });
}

function read(text: string): LogLine {
    // Docker's classic builder ("Step 3/14 : COPY . .") and BuildKit ("#8 [3/14] COPY . .").
    const step =
        /^Step (\d+\/\d+) : (\w+)(.*)$/.exec(text) ??
        /^#\d+ \[(?:[\w-]+ )?(\d+\/\d+)\] (\w+)(.*)$/.exec(text);
    if (step) {
        return {
            kind: 'step',
            tokens: [
                { text: `${step[1].padEnd(7)}`, tone: 'quiet' },
                { text: step[2], tone: 'keyword' },
                { text: step[3], tone: 'plain' },
            ],
        };
    }
    const stamp = STAMP.exec(text)?.[0] ?? '';
    const said = text.slice(stamp.length);
    const lead: LogToken[] = stamp ? [{ text: stamp, tone: 'quiet' }] : [];
    const done = DONE.exec(said);
    if (done) {
        return {
            kind: 'line',
            tokens: [
                ...lead,
                { text: done[1], tone: 'plain' },
                { text: done[2], tone: 'good' },
            ],
        };
    }
    const tone: LogTone | null = NO_ERRORS.test(said)
        ? null
        : WARN.test(said)
          ? 'warn'
          : BAD.test(said)
            ? 'bad'
            : GOOD.test(said)
              ? 'good'
              : null;

    return {
        kind: tone === 'bad' ? 'wrap' : 'line',
        tokens: [...lead, ...(tone ? [{ text: said, tone }] : tokens(said))],
    };
}

/** How a line starts, so a run of the same thing (74 packages downloading) can be folded. */
const opening = (text: string): string | null =>
    /^\s*(?:[-•*]\s+)?(?:[A-Za-z]+ing\b|PHP Deprecated)/
        .exec(text.replace(STAMP, ''))?.[0]
        .trim() ?? null;

const RUN = 5;
const SHOWN = 2;

/**
 * The log to show. Folded, it leaves out the noise and shortens long runs; `every` gives each line
 * as it came, still coloured.
 */
export function readLog(
    raw: string[],
    every: boolean,
    more: (count: number) => string,
): { lines: LogLine[]; folded: number } {
    const all = raw.map((line) => line.replace(ANSI, '').trimEnd());
    const kept = all.filter((line) => !NOISE.some((rule) => rule.test(line)));
    const lines: LogLine[] = [];
    let shown = 0;
    for (let i = 0; i < kept.length;) {
        const start = opening(kept[i]);
        let end = i + 1;
        while (start && end < kept.length && opening(kept[end]) === start)
            end++;
        const run = kept.slice(i, end);
        const cut = run.length > RUN;
        for (const line of cut ? run.slice(0, SHOWN) : run) {
            lines.push(read(line));
            shown++;
        }
        if (cut) {
            lines.push({
                kind: 'more',
                tokens: [{ text: more(run.length - SHOWN), tone: 'quiet' }],
            });
        }
        i = end;
    }
    const folded = all.length - shown;

    return every ? { lines: all.map(read), folded } : { lines, folded };
}
