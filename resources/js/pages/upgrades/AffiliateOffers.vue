<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Check, ClipboardCopy, ExternalLink, Gift, Lightbulb, Sparkles, Target } from '@lucide/vue';
import { computed, ref } from 'vue';
import BonusPageShell from '@/components/bonus/BonusPageShell.vue';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: '30 Proven Affiliate Offers' }] },
});

type Offer = {
    name: string;
    category: string;
    jv: string;
    request: string;
    what: string;
    buyers: string[];
    angle: string;
    prompt: string;
    note?: string;
};

const categories = [
    'AI Client Acquisition & Business Growth',
    'AI Marketing & Social Media',
    'AI Video, Animation & Creative Production',
    'AI Business Creation, Automation & SaaS',
    'AI Sales, Customer Engagement & Live Commerce',
    'Digital Business & Sales Automation',
];

const jvz = (id: number) => `https://www.jvzoo.com/affiliate/affiliateinfonew/index/${id}`;

const offers: Offer[] = [
    {
        name: 'LocalMint AI',
        category: categories[0],
        jv: 'https://localmintai.com/jv/',
        request: jvz(466037),
        what: 'An AI-powered client acquisition tool that helps users discover local businesses that may need digital marketing services, identify business-owner contact information, generate personalized sales pitches and prepare automated follow-ups.',
        buyers: ['Digital marketing agencies', 'Freelance web designers', 'SEO consultants', 'Local lead generation professionals', 'Website development agencies', 'People starting online service businesses'],
        angle: 'Find businesses that need your services without spending hours manually searching for prospects.',
        prompt: 'Find digital marketing agency owners, freelance web designers, SEO consultants and aspiring local marketing entrepreneurs who are interested in acquiring local business clients. Identify people discussing lead generation, client acquisition, website design services and local business marketing. Start personalized conversations around how AI can simplify finding potential customers and generating new business opportunities. Introduce LocalMint AI where relevant.',
    },
    {
        name: 'SociFusion',
        category: categories[0],
        jv: 'https://mylaunchinfo.com/socifusion-jv/',
        request: jvz(466053),
        what: 'An AI-powered customer acquisition platform combining prospect discovery, multichannel outreach, CRM, automated follow-ups, lead qualification and AI voice agents that can make calls and help convert prospects into customers.',
        buyers: ['Digital marketing agencies', 'Sales professionals', 'Affiliate marketers', 'Lead generation businesses', 'Consultants and coaches', 'Entrepreneurs and business owners'],
        angle: 'Discover prospects, start conversations across multiple channels and deploy AI agents to help turn leads into paying customers.',
        prompt: 'Find agency owners, entrepreneurs, consultants, sales professionals and business owners looking for ways to automate customer acquisition. Identify people discussing prospecting, sales automation, AI calling, lead qualification, follow-up systems and customer acquisition. Initiate personalized conversations about building a more automated sales operation and introduce SociFusion as a potential solution.',
    },
    {
        name: 'MapMatic',
        category: categories[0],
        jv: 'https://mylaunchinfo.com/mapmatic/',
        request: jvz(462101),
        what: 'A Google Maps-powered local client acquisition system that identifies businesses with missing, outdated or poor-quality websites and uses AI to generate personalized website previews that can be presented to business owners.',
        buyers: ['Web designers', 'Digital marketing agencies', 'Freelancers', 'Local SEO consultants', 'Website resellers', 'People interested in starting a web design business'],
        angle: 'Find local businesses that need websites and show them what their new website could look like before they pay you.',
        prompt: 'Identify web designers, freelancers, local SEO consultants and aspiring digital agency owners who want to acquire more website design clients. Search for people discussing Google Maps lead generation, website development, local business prospecting and agency growth. Start relevant conversations about using AI-generated website previews to make client acquisition easier. Introduce MapMatic.',
    },
    {
        name: 'ProfitMaps AI',
        category: categories[0],
        jv: 'https://profitmapsai.com/jv',
        request: jvz(455471),
        what: 'A local SEO and Google Maps analysis platform that scans business visibility across geographic grid points, creates ranking reports and helps users identify opportunities to sell local marketing services.',
        buyers: ['Local SEO agencies', 'SEO consultants', 'Digital marketing freelancers', 'Website designers', 'Local marketing service providers'],
        angle: 'Turn local Google Maps ranking analysis into a service businesses can pay you for.',
        prompt: 'Find local SEO consultants, digital agencies and freelancers interested in Google Maps rankings, local search optimization and selling SEO services. Identify people looking for tools to demonstrate ranking problems to prospective clients. Start personalized conversations about using visual local ranking reports to identify business opportunities. Introduce ProfitMaps AI.',
    },
    {
        name: 'ClickAction AI',
        category: categories[0],
        jv: 'https://clickactionai.com/jv/',
        request: jvz(458306),
        what: 'An AI browser agent that can research websites, navigate pages, perform repetitive browser tasks, find leads, enter data and complete multistep online workflows from natural-language instructions.',
        buyers: ['Freelancers', 'Virtual assistants', 'Affiliate marketers', 'Digital agencies', 'Online entrepreneurs', 'eCommerce operators'],
        angle: 'Move beyond AI that simply gives instructions. Use AI that can operate a browser and complete actual tasks.',
        prompt: 'Find freelancers, virtual assistants, affiliate marketers and business owners who spend significant time performing repetitive browser tasks, researching prospects, transferring data or managing multiple websites. Start personalized conversations about AI browser automation and introduce ClickAction AI.',
    },
    {
        name: 'DM Commander',
        category: categories[0],
        jv: 'https://getdmcommander.com/jv/',
        request: jvz(456323),
        what: 'An AI-powered direct-message prospecting platform with agents that discover relevant discussions on Reddit and X, write personalized first messages, prepare follow-ups and organize replies. Messages wait for user approval before being sent.',
        buyers: ['Affiliate marketers', 'Digital product sellers', 'Online entrepreneurs', 'Lead generation specialists', 'Freelancers', 'People interested in organic customer acquisition'],
        angle: 'Find people already discussing topics related to what you sell and turn those conversations into potential sales opportunities.',
        prompt: 'Identify affiliate marketers, digital product sellers, freelancers and online entrepreneurs who want to generate leads through social conversations rather than relying entirely on paid advertisements. Find people discussing Reddit marketing, X prospecting, DM automation and organic customer acquisition. Introduce DM Commander as a tool for discovering relevant conversations and preparing personalized outreach.',
    },
    {
        name: 'BuzzFarms AI',
        category: categories[1],
        jv: 'https://buzzfarms.io/jv/',
        request: jvz(456895),
        what: 'An AI-powered content and marketing automation platform built around specialized agents that research market opportunities, build websites, create content, discover traffic opportunities and optimize marketing activities.',
        buyers: ['Affiliate marketers', 'Niche website owners', 'Content marketers', 'SEO professionals', 'eCommerce entrepreneurs', 'Digital publishers'],
        angle: 'Build AI-powered marketing properties that research opportunities, create content and pursue traffic growth.',
        prompt: 'Find affiliate marketers, niche website owners, SEO professionals and content entrepreneurs interested in building automated content businesses. Identify people discussing niche websites, organic traffic, AI content creation, affiliate marketing and website monetization. Introduce BuzzFarms AI as a potential way to streamline their content and marketing operations.',
    },
    {
        name: 'Viral Dashboard',
        category: categories[1],
        jv: 'https://viraldashboard.io/jvz/partners/',
        request: jvz(455617),
        what: 'An AI social media management platform that plans content calendars, creates captions and graphics, publishes to multiple social platforms, manages conversations and provides analytics and competitor tracking.',
        buyers: ['Social media agencies', 'Marketing consultants', 'Freelancers', 'Content creators', 'Small business owners', 'Social media managers'],
        angle: 'Manage an entire social media agency workflow from one dashboard.',
        prompt: 'Find social media managers, marketing agency owners, freelancers and small business owners struggling to consistently create and publish content across multiple platforms. Start conversations around social media management, content calendars, client reporting and agency automation. Introduce Viral Dashboard.',
    },
    {
        name: 'ViralForge AI',
        category: categories[1],
        jv: 'https://viralforgeai.io/partners/',
        request: jvz(457399),
        what: 'An AI-powered short-form video creation and publishing solution featuring trend research, video scripting, AI presenters, voice generation, scheduling and social publishing.',
        buyers: ['TikTok creators', 'Affiliate marketers', 'Social media agencies', 'Influencers', 'Content entrepreneurs', 'Businesses looking to scale video marketing'],
        angle: 'Discover trends, create engaging videos and automate content publishing without being on camera.',
        prompt: 'Find TikTok creators, affiliate marketers, social media agencies and entrepreneurs interested in faceless video marketing, short-form content and automated social media growth. Start conversations about producing consistent video content without filming everything manually. Introduce ViralForge AI.',
        note: 'Looking for another way in? Try the social video angle: target creators and agencies who want to scale short-form video, and use this same ViralForge AI offer and affiliate link. It is an extra campaign angle, not a separate offer.',
    },
    {
        name: 'TokMax AI',
        category: categories[1],
        jv: 'https://www.tokmaxai.com/jv/',
        request: jvz(455009),
        what: 'An AI-powered video creation and TikTok content automation platform that generates cinematic videos from ideas, adds voiceovers, captions and music, and helps schedule content.',
        buyers: ['TikTok creators', 'Faceless channel operators', 'Affiliate marketers', 'Influencers', 'Video marketing agencies', 'Social media entrepreneurs'],
        angle: 'Launch and manage a faceless TikTok content operation with AI.',
        prompt: 'Find aspiring TikTok creators, affiliate marketers and online entrepreneurs interested in faceless content creation and automated video publishing. Identify people asking how to create videos without recording themselves or learning editing software. Introduce TokMax AI as a potential solution.',
    },
    {
        name: 'Postonomous',
        category: categories[1],
        jv: 'https://www.postonomous.com/partners',
        request: jvz(453041),
        what: 'An AI content creation and publishing platform that generates social posts, reels and long-form videos, evaluates content with AI personas and helps users select content before publishing across multiple networks. It also offers white-label capabilities.',
        buyers: ['Social media agencies', 'Content creators', 'Marketing consultants', 'Digital entrepreneurs', 'Personal brands', 'Businesses managing multiple social accounts'],
        angle: 'Create, evaluate and publish content using AI before committing to a campaign.',
        prompt: 'Find content creators, social media agency owners and digital marketers looking for better ways to produce engaging social content. Identify people discussing content strategy, AI video generation, social publishing and content performance. Introduce Postonomous and its AI content evaluation workflow.',
    },
    {
        name: 'RocketToons AI',
        category: categories[2],
        jv: 'https://rockettoons.pro/jv/',
        request: jvz(454001),
        what: 'An AI cartoon video creation platform that transforms ideas into animated cartoon shows featuring consistent characters, dialogue, singing and movement.',
        buyers: ['YouTube creators', 'Animation enthusiasts', 'Content creators', "Children's content publishers", 'Video marketing agencies', 'Storytellers'],
        angle: 'Turn creative ideas into animated cartoon videos without drawing or learning animation.',
        prompt: "Find YouTube creators, aspiring animators, storytellers and content entrepreneurs interested in producing cartoon videos and animated entertainment. Look for people discussing faceless YouTube channels, animation, children's content and video production. Introduce RocketToons AI.",
    },
    {
        name: 'StreetSpeakX',
        category: categories[2],
        jv: 'https://www.streetspeakx.com/jv',
        request: jvz(459609),
        what: 'An AI video creation platform that transforms a keyword into street-interview-style videos designed to attract attention and generate engagement.',
        buyers: ['Social media marketers', 'Affiliate marketers', 'Content creators', 'Video advertising agencies', 'Digital product sellers', 'Entrepreneurs interested in viral-style marketing'],
        angle: 'Create attention-grabbing street interview videos without filming real interviews yourself.',
        prompt: 'Find social media marketers, affiliate marketers and content creators interested in viral-style video marketing, short-form content and audience engagement. Identify people discussing street interviews, faceless videos, social media growth and creative advertising. Introduce StreetSpeakX.',
    },
    {
        name: 'SuperPlug AI',
        category: categories[2],
        jv: 'https://thesuperplug.com/partners/',
        request: jvz(454663),
        what: 'An AI-powered creative production engine that connects with ChatGPT, Claude and Grok to create videos, graphics, websites, voiceovers, presentations and other marketing assets through AI conversations.',
        buyers: ['Digital marketers', 'Freelancers', 'Creative agencies', 'Entrepreneurs', 'Content creators', 'Small business owners'],
        angle: 'Turn your everyday AI assistant into a production studio for marketing assets and creative projects.',
        prompt: 'Find digital marketers, freelancers, agency owners and entrepreneurs who regularly need videos, graphics, websites, promotional materials and marketing content. Identify people interested in AI creative production and workflow automation. Introduce SuperPlug AI as a way to produce multiple types of creative assets through familiar AI assistants.',
    },
    {
        name: 'TubeOS X',
        category: categories[2],
        jv: 'https://www.tubeosx.com/jv',
        request: jvz(451667),
        what: 'A YouTube-focused operating system designed to help users plan, create and publish branded videos, improve search visibility and develop revenue-oriented YouTube content workflows.',
        buyers: ['YouTube creators', 'Affiliate marketers', 'Video marketers', 'Faceless channel operators', 'Online business owners', 'Content agencies'],
        angle: 'Build a YouTube content and monetization operation using AI-assisted video workflows.',
        prompt: 'Find YouTube creators, affiliate marketers and entrepreneurs interested in growing YouTube channels, creating branded videos and generating revenue from video content. Identify people discussing YouTube SEO, faceless channels, content automation and video marketing. Introduce TubeOS X.',
    },
    {
        name: 'ClawBooks AI',
        category: categories[2],
        jv: 'https://www.clawbooksai.com/jv/',
        request: jvz(450701),
        what: 'An AI-powered interactive book and publication creation platform that transforms ideas, keywords, URLs, PDFs and images into interactive publications with multimedia elements, clickable calls to action and lead capture.',
        buyers: ['Authors', 'Coaches', 'Course creators', 'Consultants', 'Digital publishers', 'Information marketers'],
        angle: 'Transform knowledge and ideas into interactive digital publications without traditional publishing complexity.',
        prompt: 'Find authors, coaches, consultants, course creators and information marketers interested in creating digital books, interactive publications and lead magnets. Identify people discussing ebook publishing, educational content, digital products and knowledge monetization. Introduce ClawBooks AI.',
    },
    {
        name: 'ComicVideos AI',
        category: categories[2],
        jv: 'https://sales.comicvideosai.com/jv/',
        request: jvz(454617),
        what: 'An AI comic-style video creation platform that turns ideas into complete comic videos with consistent characters, scripts, artwork, voiceovers, captions and music. It also supports comic book creation.',
        buyers: ['YouTube creators', 'Storytellers', 'Animation enthusiasts', 'Social media creators', 'Affiliate marketers', 'Digital content agencies'],
        angle: 'Create comic-style videos and stories without drawing, writing scripts or editing manually.',
        prompt: 'Find YouTube creators, storytellers, animation enthusiasts and social media marketers interested in comic-style videos, animated storytelling and faceless content creation. Identify people discussing comic videos, consistent AI characters and digital storytelling. Introduce ComicVideos AI.',
    },
    {
        name: 'The Cinema Studio',
        category: categories[2],
        jv: 'https://thecinemastudio.com/partners/',
        request: jvz(450873),
        what: 'An AI filmmaking platform that turns ideas, scripts and templates into cinematic short films using AI story development, character creation, storyboards, scenes, narration and music.',
        buyers: ['Filmmakers', 'Video creators', 'Storytellers', 'Creative agencies', 'YouTube publishers', 'Video marketing professionals'],
        angle: 'Produce cinematic short films from simple ideas without mastering traditional film production or prompt engineering.',
        prompt: 'Find filmmakers, video creators, storytellers and creative agencies interested in AI filmmaking, short-form movies and cinematic storytelling. Identify people discussing video production, film creation, AI-generated scenes and creative content services. Introduce The Cinema Studio.',
    },
    {
        name: 'CinematicSites AI',
        category: categories[2],
        jv: 'https://cinematicsitesai.com/jv',
        request: jvz(449123),
        what: 'An AI website creation solution focused on simplifying website development by generating website structures, content, sections, images and layouts with less manual design work.',
        buyers: ['Web designers', 'Freelancers', 'Digital agencies', 'Entrepreneurs', 'Website resellers', 'Small business owners'],
        angle: 'Create professional websites without spending hours designing every section manually.',
        prompt: 'Find freelance web designers, digital agencies and entrepreneurs interested in building websites faster using AI. Identify people discussing website development, website design services, no-code builders and selling websites to local businesses. Introduce CinematicSites AI.',
    },
    {
        name: 'ExpertVerse AI',
        category: categories[3],
        jv: 'https://expertverseai.com/jv/',
        request: jvz(458923),
        what: 'An AI course creation and delivery platform that turns a photo into an AI tutor, generates educational courses and allows students to interact with AI tutors through text and voice. Includes a student portal and checkout.',
        buyers: ['Coaches', 'Consultants', 'Course creators', 'Educators', 'Subject matter experts', 'Online training businesses'],
        angle: 'Turn your expertise into an AI-powered learning experience that can teach and answer student questions.',
        prompt: 'Find coaches, consultants, course creators, educators and subject matter experts interested in creating and selling online courses. Identify people discussing course creation, online education, AI tutors, digital training and knowledge monetization. Introduce ExpertVerse AI.',
    },
    {
        name: 'BizInGPT',
        category: categories[3],
        jv: 'https://bizingpt.com/jv/',
        request: jvz(457221),
        what: 'A platform for creating business-specific experiences inside ChatGPT, enabling local businesses, websites, online stores and SaaS companies to make their services discoverable and interactive through ChatGPT.',
        buyers: ['Digital agencies', 'Local business consultants', 'Marketing freelancers', 'Website developers', 'SaaS entrepreneurs', 'Small business owners'],
        angle: 'Help businesses make their products and services accessible through AI-powered conversations.',
        prompt: 'Find digital marketing agencies, website developers, local business consultants and entrepreneurs interested in AI-powered customer experiences. Identify people discussing ChatGPT integrations, business automation, AI discovery and online customer engagement. Introduce BizInGPT.',
    },
    {
        name: 'Martsi',
        category: categories[3],
        jv: 'https://getmartsi.com/affiliate',
        request: jvz(456007),
        what: 'An AI-powered multi-vendor marketplace builder that enables entrepreneurs to create marketplaces for physical products, digital products, services and rentals. Includes vendor management, AI moderation, custom branding and marketplace monetization features.',
        buyers: ['Entrepreneurs', 'Marketplace founders', 'Digital agencies', 'Local business owners', 'eCommerce consultants', 'Startup founders'],
        angle: 'Launch your own marketplace and earn commissions from transactions without building the underlying software from scratch.',
        prompt: 'Find entrepreneurs, startup founders, digital agencies and business owners interested in launching online marketplaces, multi-vendor platforms, service directories and eCommerce businesses. Identify people discussing marketplace business models, vendor platforms and online commerce. Introduce Martsi.',
    },
    {
        name: 'AIBizEngine',
        category: categories[3],
        jv: 'https://aibizengine.com/jv/',
        request: jvz(452589),
        what: 'An AI business creation platform that transforms a niche, keyword or idea into a business setup with products, branding, marketing assets, books and marketplace listings.',
        buyers: ['Aspiring entrepreneurs', 'Affiliate marketers', 'Digital product creators', 'Online business builders', 'Freelancers', 'People interested in AI-powered business creation'],
        angle: 'Turn an idea into a structured online business using AI.',
        prompt: 'Find aspiring entrepreneurs, digital product creators, affiliate marketers and online business beginners interested in launching businesses with AI. Identify people discussing online business creation, product development, digital entrepreneurship and business automation. Introduce AIBizEngine.',
    },
    {
        name: 'ClickStaff AI',
        category: categories[3],
        jv: 'https://clickstaffai.com/jv',
        request: jvz(451045),
        what: 'An AI Chief of Staff platform designed to coordinate specialized AI agents, organize complex assignments and deliver business projects from a single instruction.',
        buyers: ['Entrepreneurs', 'Business owners', 'Agency founders', 'Consultants', 'Business executives', 'Productivity-focused professionals'],
        angle: 'Deploy an AI executive team to coordinate business work rather than relying on a collection of disconnected AI tools.',
        prompt: 'Find entrepreneurs, business owners, agency founders and consultants interested in AI employees, business automation, workflow orchestration and productivity systems. Identify people discussing managing multiple business tasks and coordinating teams. Introduce ClickStaff AI.',
    },
    {
        name: 'CueVue',
        category: categories[4],
        jv: 'https://cuevue.live/partners',
        request: jvz(452919),
        what: 'A live website engagement platform that adds an AI-powered LiveRep to an existing website. It listens to visitors, answers questions using approved business information and helps visitors enquire, book or take the next step.',
        buyers: ['Website owners', 'Digital marketing agencies', 'eCommerce businesses', 'Service businesses', 'Lead generation agencies', 'Website developers'],
        angle: 'Turn passive website visitors into active conversations with an AI representative.',
        prompt: 'Find website owners, digital marketing agencies, eCommerce operators and service businesses interested in converting more website visitors into enquiries and customers. Identify people discussing website conversion, live chat, customer engagement and appointment bookings. Introduce CueVue.',
    },
    {
        name: 'LiveStreamingSalesAgentsAI',
        category: categories[4],
        jv: 'https://livestreamingsalesagentsai.com/jv/',
        request: jvz(451077),
        what: 'An AI-powered live-selling and streaming platform featuring agents that manage broadcasts, answer comments, launch engagement activities and detect buying intent across multiple social platforms.',
        buyers: ['Affiliate marketers', 'eCommerce sellers', 'Coaches and consultants', 'Content creators', 'Digital product sellers', 'Marketing agencies'],
        angle: 'Turn recorded videos and product demonstrations into AI-assisted live-selling events.',
        prompt: 'Find affiliate marketers, eCommerce sellers, digital product owners, coaches and content creators interested in live selling and social commerce. Identify people discussing livestream marketing, automated sales, live video engagement and selling through social platforms. Introduce LiveStreamingSalesAgentsAI.',
    },
    {
        name: 'AutoAffiliate360',
        category: categories[5],
        jv: 'https://jv.autoaffiliate360.com/',
        request: jvz(455425),
        what: 'An AI-powered affiliate marketing automation platform designed to streamline multiple affiliate marketing activities, including offer discovery, funnel creation, promotional content, traffic generation and campaign management.',
        buyers: ['Affiliate marketers', 'JVZoo marketers', 'Digital entrepreneurs', 'Beginners in affiliate marketing', 'Content marketers', 'Online business owners'],
        angle: 'Simplify the multiple tasks involved in running an affiliate marketing business with AI-powered assistance.',
        prompt: 'Find affiliate marketers, JVZoo affiliates, digital entrepreneurs and beginners interested in automating affiliate marketing. Identify people discussing affiliate funnels, offer research, email promotions, traffic generation and affiliate business automation. Introduce AutoAffiliate360.',
    },
];

const steps = [
    { title: 'Choose an offer', text: 'Pick the product that matches your interests or target market.' },
    { title: 'Visit the partner page', text: 'Open its affiliate partner page to see the vendor’s instructions.' },
    { title: 'Apply as an affiliate', text: 'Submit your application using your correct affiliate account details.' },
    { title: 'Notify our team', text: 'Send us your affiliate username so we can help with your approval.' },
    { title: 'Launch your campaign', text: 'Once approved, copy the campaign prompt into SociFusion to find and engage buyers.' },
];

const notifyDetails = [
    'Your full name',
    'Your JVZoo affiliate username, where applicable',
    'The product(s) you have applied to promote',
    'Your affiliate application status',
];

const active = ref<string>('all');
const filtered = computed(() => (active.value === 'all' ? offers : offers.filter((o) => o.category === active.value)));
const count = (c: string) => offers.filter((o) => o.category === c).length;
const numberOf = (o: Offer) => offers.indexOf(o) + 1;

const copied = ref<string | null>(null);
async function copyPrompt(o: Offer) {
    try {
        await navigator.clipboard.writeText(o.prompt);
        copied.value = o.name;
        setTimeout(() => {
            if (copied.value === o.name) copied.value = null;
        }, 2000);
    } catch {
        copied.value = null;
    }
}

const chip = 'rounded-full border px-3 py-1.5 text-xs font-medium transition-colors';
const chipOn = 'border-blue-600 bg-blue-600 text-white shadow-sm';
const chipOff = 'border-border bg-background text-muted-foreground hover:border-blue-300 hover:text-foreground dark:hover:border-blue-800';
</script>

<template>
    <Head title="30 Proven Affiliate Offers" />

    <BonusPageShell
        title="The Affiliate Opportunity Vault"
        subtitle="Curated affiliate offers across AI, marketing, software and content creation, each with a ready-to-use SociFusion campaign prompt and priority approval assistance."
        badge="Unlocked"
        :icon="Gift"
    >
        <div class="space-y-6">
            <p class="text-sm leading-relaxed text-muted-foreground">
                Every offer below includes a product overview, the audience most likely to buy, a promotional angle, the vendor's affiliate application page and a
                campaign prompt you can paste straight into your SociFusion AI Sales Employee.
            </p>

            <div>
                <h2 class="mb-3 flex items-center gap-2 text-sm font-semibold text-foreground">
                    <Sparkles class="h-4 w-4 text-blue-500" />
                    How to use this vault
                </h2>
                <ol class="grid gap-2.5 sm:grid-cols-2">
                    <li v-for="(s, i) in steps" :key="s.title" class="flex gap-3 rounded-xl border border-border bg-muted/30 p-3.5">
                        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-blue-600 text-xs font-semibold text-white">{{ i + 1 }}</span>
                        <span class="min-w-0 text-sm">
                            <span class="block font-medium text-foreground">{{ s.title }}</span>
                            <span class="mt-0.5 block leading-relaxed text-muted-foreground">{{ s.text }}</span>
                        </span>
                    </li>
                </ol>
            </div>
        </div>
    </BonusPageShell>

    <div class="mx-auto flex max-w-3xl flex-col gap-5 px-4 pb-8 sm:px-6">
        <div class="flex flex-wrap gap-2">
            <button type="button" :class="[chip, active === 'all' ? chipOn : chipOff]" @click="active = 'all'">All offers ({{ offers.length }})</button>
            <button
                v-for="c in categories"
                :key="c"
                type="button"
                :class="[chip, active === c ? chipOn : chipOff]"
                @click="active = c"
            >
                {{ c }} ({{ count(c) }})
            </button>
        </div>

        <article
            v-for="o in filtered"
            :key="o.name"
            class="rounded-2xl border border-border bg-card p-5 shadow-sm sm:p-6"
        >
            <div class="flex items-start gap-3.5">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-blue-500 to-indigo-600 text-sm font-semibold text-white shadow-sm">
                    {{ String(numberOf(o)).padStart(2, '0') }}
                </span>
                <div class="min-w-0">
                    <h3 class="text-base font-semibold tracking-tight text-foreground">{{ o.name }}</h3>
                    <p class="mt-0.5 text-xs text-muted-foreground">{{ o.category }}</p>
                </div>
            </div>

            <p class="mt-4 text-sm leading-relaxed text-muted-foreground">{{ o.what }}</p>

            <div class="mt-4">
                <h4 class="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-foreground">
                    <Target class="h-3.5 w-3.5 text-blue-500" />
                    Ideal buyers
                </h4>
                <div class="flex flex-wrap gap-1.5">
                    <span
                        v-for="b in o.buyers"
                        :key="b"
                        class="rounded-full border border-border bg-muted/40 px-2.5 py-1 text-xs text-muted-foreground"
                    >
                        {{ b }}
                    </span>
                </div>
            </div>

            <div class="mt-4 rounded-xl border border-blue-200 bg-blue-50/70 p-3.5 dark:border-blue-900/50 dark:bg-blue-950/30">
                <h4 class="mb-1 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-blue-700 dark:text-blue-300">
                    <Lightbulb class="h-3.5 w-3.5" />
                    Promotional angle
                </h4>
                <p class="text-sm leading-relaxed text-foreground">{{ o.angle }}</p>
            </div>

            <div class="mt-4 rounded-xl border border-border bg-muted/30 p-3.5">
                <div class="mb-2 flex items-center justify-between gap-3">
                    <h4 class="text-xs font-semibold uppercase tracking-wide text-foreground">SociFusion campaign prompt</h4>
                    <button
                        type="button"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-border bg-background px-2.5 py-1.5 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                        @click="copyPrompt(o)"
                    >
                        <Check v-if="copied === o.name" class="h-3.5 w-3.5 text-emerald-600" />
                        <ClipboardCopy v-else class="h-3.5 w-3.5" />
                        {{ copied === o.name ? 'Copied' : 'Copy prompt' }}
                    </button>
                </div>
                <p class="text-sm leading-relaxed text-muted-foreground">{{ o.prompt }}</p>
            </div>

            <p
                v-if="o.note"
                class="mt-3 rounded-xl border border-dashed border-border px-3.5 py-2.5 text-xs leading-relaxed text-muted-foreground"
            >
                {{ o.note }}
            </p>

            <div class="mt-5 flex flex-col gap-2.5 sm:flex-row">
                <a
                    :href="o.request"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-gradient-to-b from-blue-500 to-blue-600 px-4 py-2.5 text-sm font-medium text-white shadow-sm shadow-blue-950/20 ring-1 ring-inset ring-white/15 hover:from-blue-500 hover:to-blue-700"
                >
                    <ExternalLink class="h-4 w-4" />
                    Request your affiliate link
                </a>
                <a
                    :href="o.jv"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center justify-center gap-2 rounded-xl border border-border bg-background px-4 py-2.5 text-sm font-medium text-foreground transition-colors hover:bg-muted"
                >
                    View partner page
                </a>
            </div>
        </article>

        <section class="rounded-2xl border border-emerald-200 bg-gradient-to-br from-emerald-50 to-white p-5 shadow-sm sm:p-6 dark:border-emerald-900/50 dark:from-emerald-950/30 dark:to-card">
            <h2 class="text-base font-semibold text-foreground">Priority affiliate approval assistance</h2>
            <p class="mt-1.5 text-sm leading-relaxed text-muted-foreground">
                Submitting your application is the first step. After you apply, tell our team and we will help follow up with the vendor or affiliate manager
                where possible.
            </p>
            <h3 class="mt-4 text-xs font-semibold uppercase tracking-wide text-foreground">Send us</h3>
            <ul class="mt-2 space-y-1.5">
                <li v-for="d in notifyDetails" :key="d" class="flex items-start gap-2 text-sm text-muted-foreground">
                    <Check class="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" />
                    {{ d }}
                </li>
            </ul>
        </section>
    </div>
</template>
