-- Damaged copies are listings of their own, priced far below the book. Marked,
-- they can be linked to the book without passing for its price.
CREATE TYPE public.shop_book_condition AS ENUM ('new', 'used');

ALTER TABLE public.shop_books
    ADD COLUMN condition public.shop_book_condition DEFAULT 'new'::public.shop_book_condition NOT NULL;

UPDATE public.shop_books SET condition = 'used' WHERE title ~* '\([^()]*defekt';
