/**
 * The home page hero image (Settings → Home page image). It fills its hero,
 * cropped around the centre, behind a ministry-colour overlay drawn by the
 * `.has-hero-image` rules, so the text on top stays readable on any picture.
 * The picture is decoration: the hero text says everything.
 */
export default function HeroPhoto({ url }: { url: string }) {
    return <img className="hero-photo" src={url} alt="" decoding="async" />;
}
