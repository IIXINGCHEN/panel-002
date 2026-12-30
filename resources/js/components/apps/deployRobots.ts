/**
 * The ServerOS robots a square at a time (public/images/dash/robots), so a scene can move their
 * eyes and feet. Eyes are left out: the scene draws them on the dark visor.
 */
export type RobotKey = 'headphones' | 'helmet' | 'beacon' | 'cap' | 'antennae';

/** w Ice, p Periwinkle, b ServerOS Blue, k Ink. Every one is 18 wide and its last row is its feet. */
export const ROBOTS: Record<RobotKey, string[]> = {
    headphones: [
        '....kkkkkkkkkk....',
        '...kwwwbbbbbbkk...',
        '..ppbbbbbbbbbbpp..',
        '..pbbbbbbbbbbbbp..',
        '.kpbkkkkkkkkkkppk.',
        '.kpbkkkkkkkkkkppk.',
        '.kpbkkkkkkkkkkppk.',
        '.kpbkkkkkkkkkkppk.',
        '.ppbbbbbbbbbbbppp.',
        '...bppppppppppb...',
        '....bb......bb....',
    ],
    helmet: [
        '.......bbbb.......',
        '.....bwwbbbbb.....',
        '.....wwwbbbbb.....',
        '...bbbbbbbbbbbb...',
        '..wwwwwwwwwwwwww..',
        '...pkkkkkkkkkkb...',
        '.bbpkkkkkkkkkkbbb.',
        '.bbpkkkkkkkkkkbbb.',
        '.bbpkkkkkkkkkkbbb.',
        '...pppppppppppb...',
        '....pppppppppp....',
        '.....pp....pp.....',
    ],
    beacon: [
        '.......pwwp.......',
        '.......bbbb.......',
        '........pp........',
        '....pwwwpppppp....',
        '....bbbbbbbbbb....',
        '...pbbbbbbbbbb....',
        '...pkkkkkkkkkkp...',
        '...pkkkkkkkkkkp...',
        '...pkkkkkkkkkkp...',
        '...pkkkkkkkkkkp...',
        '...bbbbbbbbbbbp...',
        '....pppppppppp....',
        '.....bb....bb.....',
    ],
    cap: [
        '........pp........',
        '........pp........',
        '.....pppppppp.....',
        '....pwwwwppppp....',
        '....pppppppppp....',
        '...wwwwwwwwwwww...',
        '.pppkkkkkkkkkkppp.',
        '.ppwkkkkkkkkkkppp.',
        '.ppwkkkkkkkkkkppp.',
        '...wkkkkkkkkkkp...',
        '...wkkkkkkkkkkp...',
        '...wppppppppppw...',
        '....ww......ww....',
    ],
    antennae: [
        '...wp........pw...',
        '...ppwwwwwwwwpp...',
        '....wwwwwwwwww....',
        '...wwwwwwwwwwww...',
        '...wkkkkkkkkkkp...',
        '.ppwkkkkkkkkkkppp.',
        '.ppwkkkkkkkkkkppp.',
        '.ppwkkkkkkkkkkppp.',
        '...wwwwwwwwwwwp...',
        '...wppppppppppw...',
        '....ww......ww....',
    ],
};

/** How many squares up from its feet the top of each one's eyes are. */
export const EYES_UP = 5;
