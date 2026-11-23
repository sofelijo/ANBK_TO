import FreeformStimulusDocument from '@/Components/FreeformStimulusDocument';
import PositionedImage from '@/Components/PositionedImage';
import StimulusDocument from '@/Components/StimulusDocument';
import { StimulusTextStyle } from '@/Components/StimulusText';
import StimulusVisual, { StimulusVisualData } from '@/Components/StimulusVisual';

type Illustration = { alt?: string; source?: string; display_width?: number; display_height?: number; document_x?: number; document_y?: number };

export type QuestionStimulusData = {
    stimulus?: string;
    illustration_url?: string;
    secondary_illustration_url?: string;
    additional_illustration_urls?: string[];
    metadata?: {
        illustration?: Illustration;
        secondary_illustration?: Illustration;
        additional_illustrations?: Illustration[];
        stimulus_text_style?: StimulusTextStyle;
        stimulus_visual?: StimulusVisualData;
        stimulus_visuals?: StimulusVisualData[];
    };
};

export default function QuestionStimulus({ question, className = '', readingLayout = true }: { question: QuestionStimulusData; className?: string; readingLayout?: boolean }) {
    const metadata = question.metadata;
    const images = [
        { url: question.illustration_url, ...metadata?.illustration },
        { url: question.secondary_illustration_url, ...metadata?.secondary_illustration },
        ...(question.additional_illustration_urls || []).map((url, index) => ({ url, ...metadata?.additional_illustrations?.[index] })),
    ];
    const visuals = metadata?.stimulus_visuals?.length ? metadata.stimulus_visuals : metadata?.stimulus_visual ? [metadata.stimulus_visual] : [];
    if (!question.stimulus && !images.some((image) => image.url) && !visuals.length) return null;

    return (
        <div className={className}>
            {visuals.map((visual, index) => <StimulusVisual key={index} visual={visual} className="mb-4" />)}
            {metadata?.illustration?.source === 'template-svg'
                ? <StimulusDocument text={question.stimulus} style={metadata?.stimulus_text_style} image={<>{images.map((image, index) => image.url && <PositionedImage key={index} src={image.url} alt={image.alt || 'Gambar stimulus'} width={image.display_width || 800} height={image.display_height || 450} className="my-3" />)}</>} />
                : <FreeformStimulusDocument
                    readingLayout={readingLayout}
                    text={question.stimulus}
                    style={metadata?.stimulus_text_style}
                    imageUrl={question.illustration_url}
                    imageAlt={metadata?.illustration?.alt}
                    imageLayout={{ x: metadata?.illustration?.document_x, y: metadata?.illustration?.document_y, width: metadata?.illustration?.display_width }}
                    secondaryImageUrl={question.secondary_illustration_url}
                    secondaryImageAlt={metadata?.secondary_illustration?.alt}
                    secondaryImageLayout={{ x: metadata?.secondary_illustration?.document_x, y: metadata?.secondary_illustration?.document_y, width: metadata?.secondary_illustration?.display_width }}
                    additionalImages={(question.additional_illustration_urls || []).map((url, index) => ({ url, alt: metadata?.additional_illustrations?.[index]?.alt, layout: { x: metadata?.additional_illustrations?.[index]?.document_x, y: metadata?.additional_illustrations?.[index]?.document_y, width: metadata?.additional_illustrations?.[index]?.display_width } }))}
                />}
        </div>
    );
}
