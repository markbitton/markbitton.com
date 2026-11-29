<?php
// Optional 'labels' name each picture.
// The hero gallery. Each hero's picture evolves: icons[n-1] at level n, the
// last one from level 10 on ("svg:..." names custom art drawn in app.js).
// The hero gallery. Anyone can pick any of these (and change the mix of
// categories that powers each one), or make their own.
// mix uses the starter category names; it's matched to the person's own
// categories by name when a hero is added.
function gt_hero_catalog() {
    return [
        'indy' => [
            'name' => 'Indiana Jones', 'meter' => 'Adventure Meter', 'emoji' => '🤠', 'icon' => 'whip',
            'color' => '#d08a2c', 'color2' => '#5a3414',
            'tagline' => 'Fortune and glory, kid.',
            'ranks' => ['Map Reader', 'Trail Scout', 'Relic Hunter', 'Temple Runner', 'Whip Master', 'Idol Snatcher', 'Grail Seeker', 'Raider of the Lost Ark'],
            'icons' => ['🗺️', '🧭', '🎒', '🔦', '🪢', '🐍', '🗿', '🏺', '🏆', '🤠'],
            'mix' => ['Physical' => 60, 'Mental' => 25, 'Emotional' => 15],
        ],
        'bond' => [
            'name' => 'James Bond', 'meter' => '007 Meter', 'emoji' => 'svg:agent', 'icon' => 'tux',
            'color' => '#9aa7b8', 'color2' => '#141a24',
            'tagline' => 'The name\'s Bond. James Bond.',
            'ranks' => ['Recruit', 'Field Agent', 'Q-Branch Regular', 'Double-O Candidate', 'Licence to Kill', 'Bespoke Tailored', 'Aston Martin Driver', '007'],
            'icons' => ['🕶️', 'svg:tux', '⌚', 'svg:pistol', '🃏', '🚁', 'svg:car', '🛥️', '🚀', 'svg:agent'],
            'mix' => ['Physical' => 30, 'Mental' => 30, 'Connection' => 20, 'Financial' => 20],
        ],
        'santa' => [
            'name' => 'Santa Claus', 'meter' => 'Santa Meter', 'emoji' => '🎅', 'icon' => 'sleigh',
            'color' => '#e0383e', 'color2' => '#1f5f3a',
            'tagline' => 'Making the list. Checking it twice.',
            'ranks' => ['Elf Apprentice', 'Toymaker', 'Cocoa Brewer', 'Reindeer Whisperer', 'Sleigh Navigator', 'Head Elf', 'Keeper of the List', 'Father Christmas'],
            'icons' => ['🧝', '🧸', '🍪', '☕', '🦌', '🛷', '🎁', '📜', '🎄', '🎅'],
            'mix' => ['Emotional' => 60, 'Spiritual' => 20, 'Financial' => 20],
        ],
        'jesus' => [
            'name' => 'Jesus', 'meter' => 'Jesus Meter', 'emoji' => 'svg:christus', 'icon' => 'dove',
            'color' => '#f2c94c', 'color2' => '#3b4a7a',
            'tagline' => 'Love one another. Then go build something.',
            'ranks' => ['Prodigal Son', 'Folded Arms', 'Good Samaritan', 'Zen Seeker', 'Lost Sheep, Found', 'Peacemaker', 'Temple Builder', 'Light of the World'],
            'icons' => ['🐖', 'svg:folded', '🫏', '🙏', 'svg:buddha', '🐑', '🕊️', 'svg:temple', '☯️', 'svg:christus'],
            'labels' => ['The Prodigal Son (welcome home!)', 'Folded Arms', 'The Good Samaritan', 'Prayer Warrior', 'Buddha Calm', 'The Lost Sheep, Found', 'Dove of Peace', 'Temple Builder (President Hinckley)', 'Balance (Yin and Yang)', 'The Christus'],
            'mix' => ['Spiritual' => 70, 'Emotional' => 30],
        ],
        'connection' => [
            'name' => 'Connection', 'meter' => 'Connection Meter', 'emoji' => '❤️‍🔥', 'icon' => 'flame',
            'color' => '#ff4f7b', 'color2' => '#5b1035',
            'tagline' => 'Keep the fire lit.',
            'ranks' => ['Spark', 'Flicker', 'Kindling', 'Flame', 'Heat Wave', 'Wildfire', 'Supernova', 'Eternal Flame'],
            'icons' => ['✨', '🕯️', '🌹', '💌', '💋', '💞', '🔥', '🌋', '💥', '❤️‍🔥'],
            'mix' => ['Connection' => 60, 'Emotional' => 40],
        ],
        'disney' => [
            'name' => 'Walt Disney', 'meter' => 'Walt Disney Meter', 'emoji' => '🏰', 'icon' => 'castle',
            'color' => '#7b6cff', 'color2' => '#16124a',
            'tagline' => 'If you can dream it, build it.',
            'ranks' => ['Dreamer', 'Sketch Artist', 'Storyteller', 'Imagineer', 'Studio Head', 'Park Builder', 'Kingdom Maker', 'Empire of Imagination'],
            'icons' => ['💭', '✏️', '🐭', '📖', '🎬', '🎡', '🎢', '🎆', '🌟', '🏰'],
            'mix' => ['Financial' => 60, 'Mental' => 30, 'Emotional' => 10],
        ],
        // More heroes for the family to choose from.
        'wonder' => [
            'name' => 'Wonder Woman', 'meter' => 'Amazon Meter', 'emoji' => '🦸‍♀️', 'icon' => 'shield',
            'color' => '#e8b923', 'color2' => '#8c1c24',
            'tagline' => 'Strength with a heart.',
            'ranks' => ['Islander', 'Trainee', 'Warrior', 'Lasso Bearer', 'Champion', 'Amazon Princess', 'Goddess of Truth', 'Wonder'],
            'icons' => ['🏝️', '🗡️', '🏹', '🪢', '⚔️', '🛡️', '👑', '⚡', '🌟', '🦸‍♀️'],
            'mix' => ['Physical' => 50, 'Emotional' => 30, 'Spiritual' => 20],
        ],
        'super' => [
            'name' => 'Superman', 'meter' => 'Man of Steel Meter', 'emoji' => '🦸‍♂️', 'icon' => 'bolt',
            'color' => '#2f7bff', 'color2' => '#b3121b',
            'tagline' => 'Up, up and away.',
            'ranks' => ['Farm Kid', 'Cub Reporter', 'Faster Than a Bullet', 'Leaps Tall Buildings', 'Hero of Metropolis', 'Justice Leaguer', 'Last Son of Krypton', 'Man of Steel'],
            'icons' => ['🌾', '📰', '💨', '🏙️', '🌍', '💎', '☀️', '⚡', '🌟', '🦸‍♂️'],
            'mix' => ['Physical' => 50, 'Emotional' => 25, 'Spiritual' => 25],
        ],
        'batman' => [
            'name' => 'Batman', 'meter' => 'Dark Knight Meter', 'emoji' => '🦇', 'icon' => 'bat',
            'color' => '#f5d020', 'color2' => '#111318',
            'tagline' => 'Prepared for anything.',
            'ranks' => ['Gotham Kid', 'Night Watcher', 'Detective', 'Gadgeteer', 'Caped Crusader', 'World\'s Greatest Detective', 'Protector of Gotham', 'The Dark Knight'],
            'icons' => ['🌃', '🔍', '🧰', '🔦', '🏍️', '🖤', '🌑', '🏙️', '🌘', '🦇'],
            'mix' => ['Mental' => 40, 'Physical' => 40, 'Financial' => 20],
        ],
        'wizard' => [
            'name' => 'The Wizard', 'meter' => 'Wizard Meter', 'emoji' => '🧙', 'icon' => 'wand',
            'color' => '#b06cff', 'color2' => '#1d0f3d',
            'tagline' => 'Study hard. Cast big.',
            'ranks' => ['Muggle', 'First Year', 'Spell Caster', 'Potions Master', 'Prefect', 'Head of House', 'Archmage', 'Grand Wizard'],
            'icons' => ['📚', '🪄', '🦉', '🧪', '🔮', '🐉', '📜', '⚗️', '🌌', '🧙'],
            'mix' => ['Mental' => 70, 'Spiritual' => 15, 'Emotional' => 15],
        ],
        'cap' => [
            'name' => 'Captain America', 'meter' => 'Captain Meter', 'emoji' => '🛡️', 'icon' => 'star',
            'color' => '#3a6df0', 'color2' => '#a3121e',
            'tagline' => 'I can do this all day.',
            'ranks' => ['Brooklyn Kid', 'Enlisted', 'Super Soldier', 'Shield Thrower', 'Howling Commando', 'Avenger', 'First Avenger', 'The Captain'],
            'icons' => ['🏙️', '🎖️', '💪', '🏃', '🪖', '🦅', '🗽', '🎗️', '⭐', '🛡️'],
            'mix' => ['Physical' => 50, 'Emotional' => 25, 'Spiritual' => 25],
        ],
        'astro' => [
            'name' => 'Astronaut', 'meter' => 'Mission Control Meter', 'emoji' => '🚀', 'icon' => 'rocket',
            'color' => '#35d0ff', 'color2' => '#0b1640',
            'tagline' => 'Go for launch.',
            'ranks' => ['Stargazer', 'Cadet', 'Pilot', 'Mission Specialist', 'Spacewalker', 'Commander', 'Moonwalker', 'Starfleet Legend'],
            'icons' => ['🔭', '🛩️', '🧑‍🚀', '🛰️', '🌕', '🪐', '☄️', '🌌', '🌠', '🚀'],
            'mix' => ['Mental' => 50, 'Physical' => 40, 'Emotional' => 10],
        ],
        'ninja' => [
            'name' => 'Ninja', 'meter' => 'Shadow Meter', 'emoji' => '🥷', 'icon' => 'star4',
            'color' => '#22c55e', 'color2' => '#0a1f14',
            'tagline' => 'Silent. Focused. Unstoppable.',
            'ranks' => ['White Belt', 'Yellow Belt', 'Green Belt', 'Blue Belt', 'Brown Belt', 'Black Belt', 'Shadow Master', 'Grandmaster'],
            'icons' => ['⚪', '🟡', '🟢', '🔵', '🟤', '⚫', '🗡️', '🌙', '🐉', '🥷'],
            'mix' => ['Physical' => 50, 'Mental' => 30, 'Spiritual' => 20],
        ],
        'lincoln' => [
            'name' => 'Abraham Lincoln', 'meter' => 'Honest Abe Meter', 'emoji' => '🎩', 'icon' => 'hat',
            'color' => '#c9b28a', 'color2' => '#2a2118',
            'tagline' => 'With firmness in the right.',
            'ranks' => ['Rail Splitter', 'Shopkeeper', 'Country Lawyer', 'Debater', 'Congressman', 'Emancipator', 'President', 'Honest Abe'],
            'icons' => ['🪓', '🏪', '📜', '🎤', '🏛️', '⚖️', '🗽', '🇺🇸', '📃', '🎩'],
            'mix' => ['Mental' => 40, 'Spiritual' => 30, 'Emotional' => 30],
        ],
        'princess' => [
            'name' => 'Princess', 'meter' => 'Royal Meter', 'emoji' => '👑', 'icon' => 'crown',
            'color' => '#ff8fd0', 'color2' => '#4a1b5c',
            'tagline' => 'Brave, kind and a little bit magic.',
            'ranks' => ['Village Girl', 'Lady in Waiting', 'Duchess', 'Princess', 'Crown Princess', 'Queen', 'Empress', 'Legend of the Realm'],
            'icons' => ['🌼', '🎀', '💐', '🦄', '👗', '🏰', '💎', '👸', '✨', '👑'],
            'mix' => ['Emotional' => 40, 'Mental' => 30, 'Physical' => 30],
        ],
        'mother' => [
            'name' => 'Mother Teresa', 'meter' => 'Saint Meter', 'emoji' => '🕊️', 'icon' => 'dove',
            'color' => '#7fd3ff', 'color2' => '#123a5a',
            'tagline' => 'Do small things with great love.',
            'ranks' => ['Helper', 'Volunteer', 'Caregiver', 'Missionary', 'Servant Leader', 'Mother', 'Saint in the Making', 'Saint of the Gutters'],
            'icons' => ['🤲', '🍲', '🩹', '✉️', '🏥', '🕯️', '🙏', '💙', '🌍', '🕊️'],
            'mix' => ['Spiritual' => 50, 'Emotional' => 50],
        ],
    ];
}

function gt_default_categories() {
    // name, emoji, color
    return [
        ['Physical', '💪', '#f97316'],
        ['Mental', '🧠', '#38bdf8'],
        ['Emotional', '💛', '#facc15'],
        ['Spiritual', '🙏', '#a78bfa'],
        ['Connection', '💞', '#f43f5e'],
        ['Financial', '💰', '#22c55e'],
    ];
}

// Sub-categories made for everyone; their XP counts toward the parent.
function gt_default_subcategories() {
    // parent, name, emoji
    return [
        ['Connection', 'Romance', '🌹'],
        ['Connection', 'Sexuality', '🔥'],
        ['Connection', 'Communication', '💬'],
    ];
}

function gt_default_heroes() {
    return ['indy', 'bond', 'santa', 'jesus', 'connection', 'disney'];
}
