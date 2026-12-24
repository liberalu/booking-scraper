// Does a shop's value name the same thing as the canonical one? LIBIS and the
// shops write the same fact differently: "Murakami, Haruki" / "Haruki Murakami",
// "„Baltų lankų“ leidyba" / "Baltos lankos", PRINTED / hardcover.

function hfWords(value) {
    return (
        String(value)
            .toLowerCase()
            .replace(/ø/g, "o")
            .replace(/ł/g, "l")
            .normalize("NFD")
            .replace(/\p{M}/gu, "")
            .match(/[\p{L}\p{N}]+/gu) || []
    );
}

// Every word of the canonical name must be in the shop's author field, in any
// order; the field may credit co-authors too. "(1907–2002)" is a LIBIS suffix.
function hfSameAuthor(canonical, shop) {
    const names = hfWords(String(canonical ?? "").replace(/\([^)]*\)/g, " "));
    const credited = new Set(hfWords(shop ?? ""));
    return names.length > 0 && names.every((word) => credited.has(word));
}

// ponytail: strips Lithuanian case endings instead of keeping an alias table;
// a real rename or imprint ("Technika" / "VGTU leidykla Technika") still
// differs. Add publisher aliases in the database if those matter.
function hfPublisherKey(value) {
    return hfWords(value)
        .filter((word) => !/^(uab|vsi|leidykl|leidyb)/.test(word))
        .map((word) => word.replace(/(?<=.{2})[aeiouy]+s?$/, ""))
        .sort()
        .join(" ");
}

// LIBIS packs alternatives into one string: "A [i.e. B]", "A; B".
function hfSamePublisher(canonical, shop) {
    const key = hfPublisherKey(shop ?? "");
    return (
        key !== "" &&
        String(canonical ?? "")
            .split(/;|\[?i\.\s?e\./)
            .some((name) => hfPublisherKey(name) === key)
    );
}

// LIBIS records the carrier, shops the binding. "book" is a shop's word for a
// printed book whose binding it does not say.
const HF_FORMATS = {
    printed: ["hardcover", "paperback", "book"],
    electronic: ["ebook", "audiobook"],
    sound: ["audiobook", "cd"],
    book: ["hardcover", "paperback"],
    hardcover: ["book"],
    paperback: ["book"],
};

function hfSameFormat(canonical, shop) {
    const a = String(canonical ?? "").toLowerCase();
    const b = String(shop ?? "").toLowerCase();
    return a !== "" && (a === b || (HF_FORMATS[a] || []).includes(b));
}
