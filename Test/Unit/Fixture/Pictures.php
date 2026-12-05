<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Test\Unit\Fixture;

/**
 * Two small real pictures, 48 x 32 pixels, for the tests that run the real program.
 */
class Pictures
{
    /** A baseline JPEG. */
    private const JPEG = '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2NjIpLCBxdWFsaXR5'
        . 'ID0gOTAK/9sAQwADAgIDAgIDAwMDBAMDBAUIBQUEBAUKBwcGCAwKDAwLCgsLDQ4SEA0OEQ4LCxAWEBETFBUVFQwPFxgWFBgSFBUU'
        . '/9sAQwEDBAQFBAUJBQUJFA0LDRQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQU/8AAEQgA'
        . 'IAAwAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUS'
        . 'ITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0'
        . 'dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX2'
        . '9/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXET'
        . 'IjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKD'
        . 'hIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwD'
        . 'AQACEQMRAD8A/OLTvC27HyfpXUad4O34/d/pXcaL4W3bfk/Su80Xwdv2/J+ldmSYL+1baXueVl3EHJbU8007wLux+7/Suo074e78'
        . 'fuv0r0qPRoNNZY/JM0+Adi8AfU9q1bDw9f3pGWMS5BCxDbj8ev619JisJkWAq/VZRdastHGCvyv+9J2S80rtPdI/X8o4gqySlzWR'
        . 'wtp8PIoVVpQkSk4y5AGfxrctPBenxOqtIhJGfkBYfmAa76x8EWtls88rGTjC4yfrgc44610OneH0OBBYs2Rw0nGD9BnI/GvAxUsD'
        . 'RfJPC0qc/wCVuVWXzjBRav0ukj9qyjPpOzU2/wAPzPJvDvhbdt+T9K7tdEbTbSPy0HnynC5HQdz/AC/Oul8K+Ft+z5K6e38MG91a'
        . 'Q7DtjPlqCOmOv65r5/J83q4DIoSwrtWrNQi1vG6vKXySsmtU2n0P8rctzpSqrmeiOI8P+CFChmQKoGSTwAK6Kz0aW5fyrNPLh6eZ'
        . 't+Zv8B+tdwPDbXFwLOIfuUxvwPvN6Z9B/PNdDbeHvKxa2q/vekkgH3fYe/8AL69OGrmdPBUnhcLJ06dN8spR+OpPbkh2S6vS9m21'
        . 'Fa/s+U525NSk7t/h5s4Ox8J22nEI0Zlnx/q1HTjjJ7fz56V0tn4cuGTfIy2cHQBeD69epP0646V21j4VXTvLiihWW5OCQRwg9/f2'
        . '/wAnes/CqwygzK11d8fu/QHnr0A9vevm6uZyw0XRSVOMdHGLajH+7KaXPUnbeELX1Vk9D9rynO72fNf+vwP/2Q==';

    /** An 8-bit RGB PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAADAAAAAgCAYAAABU1PscAAAACXBIWXMAAA7EAAAOxAGVKw4bAAABfUlEQVRYw9WWyU7DMBBAp1Ao'
        . '++KG7JsIgVZRy/9/HVycauTE9nhJwYcn2bNYehpbyQoAfq4AIFTWsAEAWAULErgIEkHgMjhmBNZBIREI5xkrBK6DQCOw+WcMkxhB'
        . '4OYP6Mm1RIHbBWmd+g0E7jxSeTvLUODegdyxfx4LgQdDUoseKt+2Ao8EYmKdCcMk5iDwJCFS5GzYKfOOAs8C25mYDT251oPAC4eh'
        . 'tS2dcY8ngVcHWqd+DwKMH8YsaCz7GAAcAYC5CmzRBBjfU6gMajHDJOYgEAlXaBSIFBSavIy9NOfxDWCBtxlySVzFl7bGUiAmCMSI'
        . 'TNjr6Mm1C04gBoCE/0okRDqD2sT2VyI1EEgNeDeoPZzWC04gQxPIFLSaPGaYxAwFcqJALlyhjMdEGklcZC/NLTCBYuYNjAIFohb2'
        . 'MnbK/JkeMRYo+Yes1PBJqClNBCqCQEUQqAj0hJojAFTnnkCNJlBL+FDkRg6ntUeBRiPQCFeo5jFMNxPDDJPYLzr/TeyScO4DAAAA'
        . 'AElFTkSuQmCC';

    /**
     * The JPEG's bytes.
     *
     * @return string
     */
    public static function jpeg(): string
    {
        return (string) base64_decode(self::JPEG, true);
    }

    /**
     * The PNG's bytes.
     *
     * @return string
     */
    public static function png(): string
    {
        return (string) base64_decode(self::PNG, true);
    }
}
