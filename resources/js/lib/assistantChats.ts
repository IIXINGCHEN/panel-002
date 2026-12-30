/** One chat is kept for each person in each workspace: `${CHAT_KEY}:${user}:${workspace}`. */
const CHAT_KEY = 'assistant-agent-chat';

export function chatKey(user: number, workspace: number): string {
    return `${CHAT_KEY}:${user}:${workspace}`;
}

/** Deletes every Ask AI chat kept in this tab that isn't `mine`: all of them once nobody is signed in. */
export function forgetChats(mine: number | null): void {
    try {
        for (const key of Object.keys(sessionStorage)) {
            if (
                key === CHAT_KEY ||
                (key.startsWith(`${CHAT_KEY}:`) &&
                    !key.startsWith(`${CHAT_KEY}:${mine}:`))
            )
                sessionStorage.removeItem(key);
        }
    } catch {}
}
