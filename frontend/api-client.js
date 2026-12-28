// frontend/api-client.js - Live PHP/MySQL API client with automatic localStorage fallback when WAMP Apache is offline

(function (global) {
  const API_BASE = window.location.pathname.includes('/frontend/') ? '../api.php' : './api.php';
  const STORE_KEY = 'norwell_local_db_v1';

  const SEED_DB = {
    distributors: [
      { norland_id: 'NL-778201', username: 'superadmin', role: 'superadmin', name: 'Edson Prucka', email: 'edson@norland.com', phone: '+254700100100', country: 'KE', password: 'Prucka@2026!', sponsor_id: null, leg: 'ROOT', rank_title: 'Blue Diamond', personal_bv: 0, group_bv: 0, total_sales_usd: 0, income_m1_usd: 0, income_m2_usd: 0, income_m3_usd: 0, avatar_url: './new-2.jpg', status: 'Active', current_monthly_sales: 0, projected_monthly_sales: 0, cluster_category: 'High Potential', consecutive_months_maintained: 0, masterclass_claimed: 0 }
    ],
    datalogs: [],
    videos: [],
    events: [
      { id: 1, code: 'EVT-NBO-2026', title: 'Norland Regional Leadership Summit 2026', event_date: 'Saturday, 28th Nov 2026', venue: 'Sarit Expo Centre, Nairobi', description: 'Join Edson Prucka and top international guest speakers for an intensive 2-day in-person summit in Nairobi.', general_price_usd: 25.00, vip_price_usd: 75.00, image_url: './pruckasss.jpg', is_active: 1 }
    ],
    site_metrics: {
      site_subscribers: 0,
      site_visitors_today: 0,
      total_page_views: 0
    },
    countries: [
      { id: 1,  code: 'KE',  flag_code: 'ke', name: 'Kenya',        hub_city: 'Nairobi HQ',        share_pct: 35 },
      { id: 2,  code: 'UG',  flag_code: 'ug', name: 'Uganda',       hub_city: 'Kampala Hub',       share_pct: 20 },
      { id: 3,  code: 'TZ',  flag_code: 'tz', name: 'Tanzania',     hub_city: 'Dar es Salaam Hub', share_pct: 10 },
      { id: 4,  code: 'RWA', flag_code: 'rw', name: 'Rwanda',       hub_city: 'Kigali Hub',        share_pct: 9 },
      { id: 5,  code: 'SSD', flag_code: 'ss', name: 'South Sudan',  hub_city: 'Juba Hub',          share_pct: 7 },
      { id: 6,  code: 'ZM',  flag_code: 'zm', name: 'Zambia',       hub_city: 'Lusaka Hub',        share_pct: 6 },
      { id: 7,  code: 'CD',  flag_code: 'cd', name: 'DR Congo',     hub_city: 'Kinshasa Hub',      share_pct: 5 },
      { id: 8,  code: 'BI',  flag_code: 'bi', name: 'Burundi',      hub_city: 'Bujumbura Hub',     share_pct: 4 },
      { id: 9,  code: 'NG',  flag_code: 'ng', name: 'Nigeria',      hub_city: 'Lagos Hub',         share_pct: 3 },
      { id: 10, code: 'GH',  flag_code: 'gh', name: 'Ghana',        hub_city: 'Accra Hub',         share_pct: 2 },
      { id: 11, code: 'CM',  flag_code: 'cm', name: 'Cameroon',     hub_city: 'Douala Hub',        share_pct: 2 },
      { id: 12, code: 'ZA',  flag_code: 'za', name: 'South Africa', hub_city: 'Johannesburg Hub',  share_pct: 2 },
      { id: 13, code: 'ZW',  flag_code: 'zw', name: 'Zimbabwe',     hub_city: 'Harare Hub',        share_pct: 1 },
      { id: 14, code: 'MW',  flag_code: 'mw', name: 'Malawi',       hub_city: 'Lilongwe Hub',      share_pct: 1 },
      { id: 15, code: 'BW',  flag_code: 'bw', name: 'Botswana',     hub_city: 'Gaborone Hub',      share_pct: 1 }
    ],
    products: [
      { id: 1,  code: 'NL-WQD01', name: 'Wuqing Detox Pack', category: 'Health & Longevity', original_price: 310, discount_pct: 16, price: 260, bv: 180, opening_stock: 25, stock_added: 0, stock_quantity: 25, reorder_threshold: 10, units_sold: 12, show_price: 1, image_url: '../uploads/products/NL-WQD01.webp', description: 'Comprehensive cellular and organ detoxification pack.', status: 'In Stock' },
      { id: 2,  code: 'NL-GI01',  name: 'GI Vital Softgel', category: 'Health & Longevity', original_price: 55, discount_pct: 18, price: 45, bv: 35, opening_stock: 84, stock_added: 0, stock_quantity: 84, reorder_threshold: 15, units_sold: 240, show_price: 1, image_url: '../uploads/products/NL-GI01.webp', description: 'Flagship natural softgel for gastrointestinal mucosal healing and cellular regeneration.', status: 'In Stock' },
      { id: 3,  code: 'NL-MMP02', name: 'Micro-Molecule Peptide', category: 'Health & Longevity', original_price: 85, discount_pct: 18, price: 70, bv: 52, opening_stock: 45, stock_added: 0, stock_quantity: 45, reorder_threshold: 12, units_sold: 64, show_price: 1, image_url: '../uploads/products/NL-MMP02.webp', description: 'Bioactive small-molecule oligopeptides for rapid cellular repair and immunity.', status: 'In Stock' },
      { id: 4,  code: 'NL-HYP07', name: 'Healthway Capsules (Hypoglycemic Capsules)', category: 'Health & Longevity', original_price: 65, discount_pct: 20, price: 52, bv: 42, opening_stock: 48, stock_added: 0, stock_quantity: 48, reorder_threshold: 15, units_sold: 88, show_price: 1, image_url: '../uploads/products/NL-HYP07.webp', description: 'Botanical complex formulated to support pancreatic health and glucose regulation.', status: 'In Stock' },
      { id: 5,  code: 'NL-VIS09', name: 'Healthway Vision Capsules', category: 'Health & Longevity', original_price: 58, discount_pct: 17, price: 48, bv: 38, opening_stock: 36, stock_added: 0, stock_quantity: 36, reorder_threshold: 12, units_sold: 42, show_price: 1, image_url: '../uploads/products/NL-VIS09.webp', description: 'Targeted ocular nutrition for eye clarity and retina protection.', status: 'In Stock' },
      { id: 6,  code: 'NL-HRB10', name: 'Healthway Herbal Capsules', category: 'Health & Longevity', original_price: 54, discount_pct: 17, price: 45, bv: 34, opening_stock: 40, stock_added: 0, stock_quantity: 40, reorder_threshold: 12, units_sold: 51, show_price: 1, image_url: '../uploads/products/NL-HRB10.webp', description: 'Traditional herbal vitality capsules supporting daily energy and circulation.', status: 'In Stock' },
      { id: 7,  code: 'NL-IMP11', name: 'Immune+ Capsules', category: 'Health & Longevity', original_price: 60, discount_pct: 17, price: 50, bv: 40, opening_stock: 52, stock_added: 0, stock_quantity: 52, reorder_threshold: 15, units_sold: 73, show_price: 1, image_url: '../uploads/products/NL-IMP11.webp', description: 'Daily immune defense complex.', status: 'In Stock' },
      { id: 8,  code: 'NL-IMV12', name: 'Immune Vital Capsules', category: 'Health & Longevity', original_price: 64, discount_pct: 16, price: 54, bv: 42, opening_stock: 38, stock_added: 0, stock_quantity: 38, reorder_threshold: 12, units_sold: 47, show_price: 1, image_url: '../uploads/products/NL-IMV12.webp', description: 'Advanced immune vitality formulation.', status: 'In Stock' },
      { id: 9,  code: 'NL-PRL13', name: 'Propolis-Lecithin Capsules', category: 'Health & Longevity', original_price: 56, discount_pct: 16, price: 47, bv: 36, opening_stock: 44, stock_added: 0, stock_quantity: 44, reorder_threshold: 12, units_sold: 55, show_price: 1, image_url: '../uploads/products/NL-PRL13.webp', description: 'Bee propolis and soy lecithin synergy for vascular and liver health.', status: 'In Stock' },
      { id: 10, code: 'NL-BCR14', name: 'Natural β-Carotene Capsules', category: 'Health & Longevity', original_price: 48, discount_pct: 17, price: 40, bv: 30, opening_stock: 50, stock_added: 0, stock_quantity: 50, reorder_threshold: 15, units_sold: 62, show_price: 1, image_url: '../uploads/products/NL-BCR14.webp', description: 'Natural provitamin A antioxidant supporting vision and skin renewal.', status: 'In Stock' },
      { id: 11, code: 'NL-CAL03', name: 'Healthway Calcium Iron Zinc Capsules', category: 'Health & Longevity', original_price: 36, discount_pct: 17, price: 30, bv: 24, opening_stock: 62, stock_added: 0, stock_quantity: 62, reorder_threshold: 20, units_sold: 110, show_price: 1, image_url: '../uploads/products/NL-CAL03.webp', description: 'Triple-mineral bioavailable formula reinforcing bone density.', status: 'In Stock' },
      { id: 12, code: 'NL-NCP15', name: 'Nutrient Calcium Powder', category: 'Health & Longevity', original_price: 42, discount_pct: 17, price: 35, bv: 28, opening_stock: 55, stock_added: 0, stock_quantity: 55, reorder_threshold: 15, units_sold: 78, show_price: 1, image_url: '../uploads/products/NL-NCP15.webp', description: 'High-absorption enzymatic calcium powder.', status: 'In Stock' },
      { id: 13, code: 'NL-GCS16', name: 'Ginseng Cordyceps Sinensis Tablet Candy', category: 'Health & Longevity', original_price: 46, discount_pct: 17, price: 38, bv: 30, opening_stock: 48, stock_added: 0, stock_quantity: 48, reorder_threshold: 15, units_sold: 65, show_price: 1, image_url: '../uploads/products/NL-GCS16.webp', description: 'Chewable ginseng and cordyceps blend for stamina and focus.', status: 'In Stock' },
      { id: 14, code: 'NL-CRD17', name: 'Cordyceps Sinensis Capsules', category: 'Health & Longevity', original_price: 78, discount_pct: 17, price: 65, bv: 50, opening_stock: 34, stock_added: 0, stock_quantity: 34, reorder_threshold: 12, units_sold: 49, show_price: 1, image_url: '../uploads/products/NL-CRD17.webp', description: 'Pure Cordyceps sinensis extract for respiratory oxygenation.', status: 'In Stock' },
      { id: 15, code: 'NL-SPR18', name: 'Green Spirulina Capsules', category: 'Health & Longevity', original_price: 40, discount_pct: 18, price: 33, bv: 26, opening_stock: 70, stock_added: 0, stock_quantity: 70, reorder_threshold: 20, units_sold: 94, show_price: 1, image_url: '../uploads/products/NL-SPR18.webp', description: 'Nutrient-dense alkaline superfood.', status: 'In Stock' },
      { id: 16, code: 'NL-SBJ19', name: 'Sea-Buckthorn Protoplasmic Juice', category: 'Health & Longevity', original_price: 68, discount_pct: 18, price: 56, bv: 44, opening_stock: 30, stock_added: 0, stock_quantity: 30, reorder_threshold: 10, units_sold: 38, show_price: 1, image_url: '../uploads/products/NL-SBJ19.webp', description: 'Cold-pressed sea-buckthorn botanical juice rich in omega-7.', status: 'In Stock' },
      { id: 17, code: 'NL-KUD05', name: 'Kuding Tea', category: 'Herbal Tonics', original_price: 30, discount_pct: 17, price: 25, bv: 18, opening_stock: 40, stock_added: 0, stock_quantity: 40, reorder_threshold: 15, units_sold: 65, show_price: 1, image_url: '../uploads/products/NL-KUD05.webp', description: 'Whole-leaf bitter herbal infusion for cooling metabolic heat.', status: 'In Stock' },
      { id: 18, code: 'NL-LVC20', name: 'Longvigor Coffee', category: 'Herbal Tonics', original_price: 36, discount_pct: 17, price: 30, bv: 22, opening_stock: 65, stock_added: 0, stock_quantity: 65, reorder_threshold: 15, units_sold: 82, show_price: 1, image_url: '../uploads/products/NL-LVC20.webp', description: 'Energizing herbal-infused gourmet coffee.', status: 'In Stock' },
      { id: 19, code: 'NL-COR04', name: 'Cordyceps Coffee', category: 'Herbal Tonics', original_price: 35, discount_pct: 20, price: 28, bv: 20, opening_stock: 95, stock_added: 0, stock_quantity: 95, reorder_threshold: 20, units_sold: 140, show_price: 1, image_url: '../uploads/products/NL-COR04.webp', description: 'Aromatic coffee infused with Cordyceps militaris.', status: 'In Stock' },
      { id: 20, code: 'NL-MHP21', name: 'Men Health Care Pad', category: 'Daily Hygiene', original_price: 30, discount_pct: 17, price: 25, bv: 18, opening_stock: 80, stock_added: 0, stock_quantity: 80, reorder_threshold: 20, units_sold: 74, show_price: 1, image_url: '../uploads/products/NL-MHP21.webp', description: 'Functional far-infrared and magnetic care pad for men.', status: 'In Stock' },
      { id: 21, code: 'NL-NHP22', name: 'Nourishing Health Pad', category: 'Daily Hygiene', original_price: 30, discount_pct: 17, price: 25, bv: 18, opening_stock: 85, stock_added: 0, stock_quantity: 85, reorder_threshold: 20, units_sold: 91, show_price: 1, image_url: '../uploads/products/NL-NHP22.webp', description: 'Botanical herbal-infused feminine care pad.', status: 'In Stock' },
      { id: 22, code: 'NL-PAD02', name: 'Anion Sanitary Napkin / Anion Panty Liner', category: 'Daily Hygiene', original_price: 28, discount_pct: 21, price: 22, bv: 15, opening_stock: 150, stock_added: 0, stock_quantity: 150, reorder_threshold: 25, units_sold: 195, show_price: 1, image_url: '../uploads/products/NL-PAD02.webp', description: 'Multi-layer hygienic napkin with anion and far-infrared strip.', status: 'In Stock' },
      { id: 23, code: 'NL-HTP23', name: 'Herbal Toothpaste (Day Use)', category: 'Daily Hygiene', original_price: 16, discount_pct: 19, price: 13, bv: 10, opening_stock: 120, stock_added: 0, stock_quantity: 120, reorder_threshold: 25, units_sold: 130, show_price: 1, image_url: '../uploads/products/NL-HTP23.webp', description: 'Botanical daytime oral care paste.', status: 'In Stock' },
      { id: 24, code: 'NL-VPT24', name: 'Vital Probiotics Toothpaste (Night Use)', category: 'Daily Hygiene', original_price: 18, discount_pct: 17, price: 15, bv: 12, opening_stock: 110, stock_added: 0, stock_quantity: 110, reorder_threshold: 25, units_sold: 118, show_price: 1, image_url: '../uploads/products/NL-VPT24.webp', description: 'Probiotic nighttime toothpaste balancing oral flora.', status: 'In Stock' },
      { id: 25, code: 'NL-PRP25', name: 'Nouripad Pain Relief Patch', category: 'Daily Hygiene', original_price: 32, discount_pct: 19, price: 26, bv: 20, opening_stock: 60, stock_added: 0, stock_quantity: 60, reorder_threshold: 15, units_sold: 68, show_price: 1, image_url: '../uploads/products/NL-PRP25.webp', description: 'Soothing herbal thermal patch for joint and muscle relief.', status: 'In Stock' },
      { id: 26, code: 'NL-EYP26', name: 'Nouripad Herbal Eye Patch', category: 'Daily Hygiene', original_price: 28, discount_pct: 18, price: 23, bv: 18, opening_stock: 72, stock_added: 0, stock_quantity: 72, reorder_threshold: 15, units_sold: 84, show_price: 1, image_url: '../uploads/products/NL-EYP26.webp', description: 'Cooling botanical eye compress.', status: 'In Stock' },
      { id: 27, code: 'NL-LIP27', name: 'Norland Matte Lipstick', category: 'Beauty & Wellness', original_price: 26, discount_pct: 19, price: 21, bv: 16, opening_stock: 45, stock_added: 0, stock_quantity: 45, reorder_threshold: 12, units_sold: 39, show_price: 1, image_url: '../uploads/products/NL-LIP27.webp', description: 'Velvety botanical-enriched matte lip color.', status: 'In Stock' },
      { id: 28, code: 'NL-SKN28', name: 'Skin Rejuvenation Toner & Moisturizing Milk', category: 'Beauty & Wellness', original_price: 75, discount_pct: 17, price: 62, bv: 48, opening_stock: 32, stock_added: 0, stock_quantity: 32, reorder_threshold: 10, units_sold: 41, show_price: 1, image_url: '../uploads/products/NL-SKN28.webp', description: 'Dual-step cellular skincare duo.', status: 'In Stock' },
      { id: 29, code: 'NL-EBR29', name: 'Energy Bracelet', category: 'Beauty & Wellness', original_price: 95, discount_pct: 16, price: 80, bv: 60, opening_stock: 28, stock_added: 0, stock_quantity: 28, reorder_threshold: 8, units_sold: 35, show_price: 1, image_url: '../uploads/products/NL-EBR29.webp', description: 'Negative-ion and far-infrared bio-energy bracelet.', status: 'In Stock' },
      { id: 30, code: 'NL-HWC30', name: 'Healthway Cup', category: 'Beauty & Wellness', original_price: 140, discount_pct: 18, price: 115, bv: 85, opening_stock: 22, stock_added: 0, stock_quantity: 22, reorder_threshold: 8, units_sold: 29, show_price: 1, image_url: '../uploads/products/NL-HWC30.webp', description: 'Alkaline hydrogen-rich mineral water tumbler.', status: 'In Stock' },
      { id: 31, code: 'NL-MFP31', name: 'Magic Frying Pan', category: 'Beauty & Wellness', original_price: 220, discount_pct: 16, price: 185, bv: 130, opening_stock: 15, stock_added: 0, stock_quantity: 15, reorder_threshold: 5, units_sold: 19, show_price: 1, image_url: '../uploads/products/NL-MFP31.webp', description: 'Multi-layer low-oil healthy cookware.', status: 'In Stock' },
      { id: 32, code: 'NL-NLD32', name: 'Non-Linear D-Machine', category: 'Beauty & Wellness', original_price: 1450, discount_pct: 14, price: 1250, bv: 850, opening_stock: 6, stock_added: 0, stock_quantity: 6, reorder_threshold: 2, units_sold: 5, show_price: 1, image_url: '../uploads/products/NL-NLD32.webp', description: 'Non-linear bio-resonance wellness analyzer.', status: 'In Stock' }
    ],
    inventory_transactions: [
      { id: 1, transaction_type: 'STOCK_IN', product_id: 1, product_code: 'NL-GI01', product_name: 'Norland GI Vital Softgel (Cellular Regeneration)', quantity: 100, document_ref: 'WAYBILL-KE-8802', declared_qty: 100, ocr_detected_qty: 100, verification_status: 'VERIFIED_MATCH', verified_by: 'Edson Prucka', ocr_details: { notes: 'Supplier manifest scanned. Digits confirmed 100 units.', match: true }, created_at: '2026-11-20 14:30:00' },
      { id: 2, transaction_type: 'STOCK_OUT', product_id: 1, product_code: 'NL-GI01', product_name: 'Norland GI Vital Softgel (Cellular Regeneration)', quantity: 16, document_ref: 'INV-DISPATCH-4091', declared_qty: 16, ocr_detected_qty: 16, verification_status: 'VERIFIED_MATCH', verified_by: 'Sarah Ochieng', ocr_details: { notes: 'Sales order dispatch voucher confirmed 16 units for Mombasa center.', match: true }, created_at: '2026-11-21 16:15:00' }
    ],
    blog_posts: [
      { id: 1, title: 'How to Duplicate Your First 10 Leaders Across East Africa in 90 Days', category: 'Leadership', date_str: 'Nov 12, 2026', read_time: '5 min read', img_url: './new-3.jpg', excerpt: 'Why raw recruiting alone stalls — and how structured Tuesday Masterclasses turn new sign-ups into independent regional builders.', body_html: '<p>Most new distributors focus exclusively on personal enrollments while neglecting structured onboarding. Within the Norland system across Uganda, Kenya, South Sudan, Zambia, Burundi, and Rwanda, every new partner follows a 72-hour launch checklist:</p><ul><li><strong>Product Experience:</strong> Consuming GI Vital Softgel &amp; Anion Pads to gain conviction.</li><li><strong>Binary Leg Balance:</strong> Identifying 2 key anchor captains for Left and Right legs.</li><li><strong>Weekly Duplication:</strong> Attending Tuesday Masterclasses and regional weekend summits.</li></ul><p>When every distributor duplicates the same simple rhythm, momentum compounds exponentially without burn-out.</p>', author: 'Edson Prucka' },
      { id: 2, title: 'Cellular Vitality: Positioning Norland Health Solutions Ethically', category: 'Health Science', date_str: 'Nov 04, 2026', read_time: '4 min read', img_url: './new-4.jpg', excerpt: 'Educating families and executives on preventative gut health, micro-circulation, and long-term cellular resilience.', body_html: '<p>Sustainable network growth is always anchored in genuine product value. Rather than making exaggerated claims, Norland leaders lead with scientific education — helping busy professionals understand gastrointestinal rejuvenation, immune balance, and daily nutritional support backed by Norland’s certified formulations.</p><blockquote>"Preventative cellular nutrition is the greatest asset an entrepreneur can build."</blockquote><p>Our focus is on root-cause mucosal restoration with GI Vital Softgel, coupled with alkaline mineral balance from Calcium Iron Zinc chewables.</p>', author: 'Edson Prucka' },
      { id: 3, title: 'The Road to Blue & Silver Diamond: Mindset Shifts for Passive Cashflow', category: 'Entrepreneurship', date_str: 'Oct 26, 2026', read_time: '6 min read', img_url: './silverdiamond.jpg', excerpt: 'Lessons from the awards stage on consistency, tracking group PV telemetry, and building multi-generational freedom.', body_html: '<p>Every Silver Diamond and Blue Diamond trophy on stage represents months of quiet, consistent execution. By tracking weekly Group PV balance through the Admin portal, mentoring your left and right leg leaders equally, and staying plugged into live summits, ordinary professionals build extraordinary residual income.</p><p>Key principles include:</p><ol><li>Protecting distributor margins through controlled pricing.</li><li>Never leaving a junior leg unmentored.</li><li>Leveraging digital systems to scale beyond borders.</li></ol>', author: 'Edson Prucka' }
    ],
    gallery: [
      { id: 1,  img_url: './silverdiamond.jpg', title: 'Silver Diamond Trophy',           cat: 'awards',   label: 'Awards & Trophies' },
      { id: 2,  img_url: './new-2.jpg',          title: 'Blue Diamond • Edson Prucka',     cat: 'studio',   label: 'Studio Portraits' },
      { id: 3,  img_url: './king.jpg',           title: 'Nairobi Congress Keynote',        cat: 'keynotes', label: 'Keynotes' },
      { id: 4,  img_url: './new-1.jpg',          title: 'Silver Diamond Champions Lineup', cat: 'awards',   label: 'Awards & Trophies' },
      { id: 5,  img_url: './new-3.jpg',          title: 'Executive Mentorship Portrait',   cat: 'studio',   label: 'Studio Portraits' },
      { id: 6,  img_url: './pruckas.jpg',        title: 'Tuesday Masterclass Stage',       cat: 'keynotes', label: 'Keynotes' },
      { id: 7,  img_url: './new-4.jpg',          title: 'Norland Leadership Portrait',     cat: 'studio',   label: 'Studio Portraits' },
      { id: 8,  img_url: './winners.jpg',        title: 'East Africa Qualifiers Gala',     cat: 'awards',   label: 'Awards & Trophies' },
      { id: 9,  img_url: './edddsson.jpg',       title: 'Youth & Campus Empowerment',      cat: 'keynotes', label: 'Keynotes' },
      { id: 10, img_url: './pruckasss.jpg',      title: 'Regional Directors Summit',       cat: 'keynotes', label: 'Keynotes' }
    ],
    payments: [
      { id: 1, reference: 'PAY-PS-20261124-7701', gateway: 'paystack', payment_method: 'card', amount_usd: 45.00, currency: 'USD', customer_name: 'Grace Muthoni', customer_email: 'grace@norland.com', customer_phone: '+254722500600', product_code: 'NL-GI01', product_name: 'Norland GI Vital Softgel (Cellular Regeneration)', quantity: 1, status: 'COMPLETED', created_at: '2026-11-24 11:20:00' },
      { id: 2, reference: 'PAY-IOTEC-MOMO-20261124-3942', gateway: 'iotech', payment_method: 'mobile_money', amount_usd: 95.00, currency: 'USD', customer_name: 'David Kigozi', customer_email: 'david@norland.com', customer_phone: '+256701600700', product_code: 'NL-WIN06', product_name: 'Moutai Town Herbal Health Wine', quantity: 1, status: 'COMPLETED', created_at: '2026-11-24 13:45:00' }
    ],
    sessions: {}
  };

  function getLocalDb() {
    try {
      const raw = localStorage.getItem(STORE_KEY) || localStorage.getItem('norwell_db');
      if (raw) {
        const parsed = JSON.parse(raw);
        if (!parsed.countries) {
          parsed.countries = JSON.parse(JSON.stringify(SEED_DB.countries));
          localStorage.setItem(STORE_KEY, JSON.stringify(parsed));
        } else {
          let updated = false;
          SEED_DB.countries.forEach(sc => {
            if (!parsed.countries.some(c => c.code === sc.code)) {
              parsed.countries.push(sc);
              updated = true;
            }
          });
          if (updated) {
            localStorage.setItem(STORE_KEY, JSON.stringify(parsed));
          }
        }
        if (!parsed.gallery) {
          parsed.gallery = JSON.parse(JSON.stringify(SEED_DB.gallery));
          localStorage.setItem(STORE_KEY, JSON.stringify(parsed));
        }
        if (!parsed.payments) {
          parsed.payments = JSON.parse(JSON.stringify(SEED_DB.payments));
          localStorage.setItem(STORE_KEY, JSON.stringify(parsed));
        }
        if (Array.isArray(parsed.videos)) {
          const cleanVideos = parsed.videos.filter(v => !String(v?.youtube_id || '').startsWith('blob:'));
          if (cleanVideos.length !== parsed.videos.length) {
            parsed.videos = cleanVideos;
            localStorage.setItem(STORE_KEY, JSON.stringify(parsed));
            localStorage.setItem('norwell_db', JSON.stringify(parsed));
          }
        }
        return parsed;
      }
    } catch {}
    const clone = JSON.parse(JSON.stringify(SEED_DB));
    saveLocalDb(clone);
    return clone;
  }

  function saveLocalDb(db) {
    try {
      localStorage.setItem(STORE_KEY, JSON.stringify(db));
      localStorage.setItem('norwell_db', JSON.stringify(db));
      localStorage.setItem('videos_updated_flag', Date.now().toString());
      window.dispatchEvent(new Event('storage'));
    } catch (e) {}
  }

  function gaugeIncomeTier(m1 = 0, m2 = 0, m3 = 0) {
    const a = Number(m1) || 0, b = Number(m2) || 0, c = Number(m3) || 0;
    const monthsAt300 = (a >= 300 ? 1 : 0) + (b >= 300 ? 1 : 0) + (c >= 300 ? 1 : 0);
    const monthsAt500 = (a >= 500 ? 1 : 0) + (b >= 500 ? 1 : 0) + (c >= 500 ? 1 : 0);
    let tier = 'Entry Level';
    let rule = monthsAt300 >= 1 ? `${monthsAt300}/3 Months at $300+` : 'Building Toward $300/mo';
    if (monthsAt500 === 3) {
      tier = 'High Performer';
      rule = '$500+ Monthly (3/3 Months)';
    } else if (monthsAt300 === 3) {
      tier = 'Middle Level';
      rule = '$300+ Consistently (3/3 Months)';
    }
    return { tier, rule, months: [a, b, c], avg_monthly: Math.round(((a + b + c) / 3) * 100) / 100 };
  }

  function collectDownlinesLocal(db, sponsorId, level = 1) {
    const children = db.distributors.filter(d => d.sponsor_id === sponsorId);
    let out = [];
    for (const c of children) {
      const seedMatch = SEED_DB.distributors.find(s => s.norland_id === c.norland_id) || {};
      const m1 = c.income_m1_usd ?? seedMatch.income_m1_usd ?? 0;
      const m2 = c.income_m2_usd ?? seedMatch.income_m2_usd ?? 0;
      const m3 = c.income_m3_usd ?? seedMatch.income_m3_usd ?? 300;
      out.push({ ...c, level, income_status: gaugeIncomeTier(m1, m2, m3) });
      out = out.concat(collectDownlinesLocal(db, c.norland_id, level + 1));
    }
    return out;
  }

  function localApi(action, method, body, token, options = {}) {
    const db = getLocalDb();
    const nowStr = new Date().toTimeString().slice(0, 8);

    if (action === 'login') {
      const id = (body.identifier || '').trim();
      const pw = body.password || '';
      const user = db.distributors.find(u => u.norland_id === id || u.email === id || u.username === id);
      if (!user || user.password !== pw) {
        return { ok: false, status: 401, data: { status: 'error', message: 'Invalid username, Norland ID, or password.' } };
      }
      const tok = 'local_tok_' + Math.random().toString(36).slice(2);
      db.sessions[tok] = user.norland_id;
      db.datalogs.unshift({ time_str: nowStr, event_id: 'LOG-' + Math.floor(9100 + Math.random() * 800), category: 'AUTH_LOGIN', actor_name: user.name, actor_norland_id: user.norland_id, ip_node: 'Local Browser', description: `${user.name} signed in (${user.role})`, severity: 'SUCCESS', payload: { role: user.role } });
      saveLocalDb(db);
      const { password, ...safeUser } = user;
      return { ok: true, status: 200, data: { status: 'success', token: tok, user: safeUser } };
    }

    if (action === 'google_login') {
      let targetEmail = (body.email || body.identifier || '').trim().toLowerCase();
      let googleName = '';
      let googlePicture = '';

      if (body.credential || body.id_token) {
        try {
          const rawJwt = body.credential || body.id_token;
          const parts = rawJwt.split('.');
          if (parts.length >= 2) {
            const payload = JSON.parse(decodeURIComponent(escape(atob(parts[1].replace(/-/g, '+').replace(/_/g, '/')))));
            if (payload && payload.email) {
              targetEmail = payload.email.trim().toLowerCase();
              googleName = payload.name || payload.given_name || '';
              googlePicture = payload.picture || '';
            }
          }
        } catch (e) {
          console.warn('Could not decode Google JWT credential in local fallback:', e);
        }
      }

      let user = null;
      if (targetEmail) {
        user = db.distributors.find(u => 
          (u.email && u.email.toLowerCase() === targetEmail) || 
          (targetEmail.includes('prucka') && u.role === 'superadmin') ||
          (u.norland_id && u.norland_id.toLowerCase() === targetEmail) || 
          (u.username && u.username.toLowerCase() === targetEmail)
        );
      }
      if (!user && !targetEmail) {
        user = db.distributors.find(u => u.role === 'superadmin') || db.distributors[0];
      }
      if (!user) {
        return { ok: false, status: 404, data: { status: 'error', message: `No Norland distributor account found matching Google account '${targetEmail}'. Please sign up first to set up your cluster profile.` } };
      }
      const tok = 'local_tok_' + Math.random().toString(36).slice(2);
      db.sessions[tok] = user.norland_id;
      const redirect = (user.role === 'superadmin') ? './admin.html' : './mockup.html';
      db.datalogs.unshift({
        time_str: nowStr,
        event_id: 'LOG-' + Math.floor(9100 + Math.random() * 800),
        category: 'AUTH_LOGIN',
        actor_name: user.name,
        actor_norland_id: user.norland_id,
        ip_node: 'Google OAuth',
        description: `${user.name} signed in via Google OAuth (${user.role})`,
        severity: 'SUCCESS',
        payload: { method: 'google_oauth', role: user.role, email: user.email }
      });
      saveLocalDb(db);
      const { password, ...safeUser } = user;
      return { ok: true, status: 200, data: { status: 'success', token: tok, user: safeUser, redirect: redirect } };
    }

    if (action === 'register') {
      const { name, email, phone, country, sponsor_id, password, member_status, existing_norland_id, current_rank, entry_tier } = body;
      if (!name || !email || !password || password.length < 6) {
        return { ok: false, status: 422, data: { status: 'error', message: 'Name, valid email, and password (6+ chars) are required.' } };
      }
      if (db.distributors.some(u => u.email === email)) {
        return { ok: false, status: 409, data: { status: 'error', message: 'An account with this email already exists. Please log in.' } };
      }
      const isExisting = (member_status === 'EXISTING');
      let nlId = '';
      if (isExisting && existing_norland_id) {
        let clean = existing_norland_id.trim().toUpperCase();
        if (!clean.startsWith('NL-')) clean = 'NL-' + clean;
        nlId = clean;
      } else {
        nlId = 'NL-' + Math.floor(10000 + Math.random() * 89999);
      }
      const spExists = db.distributors.some(u => u.norland_id === sponsor_id);
      const finalSponsor = spExists ? sponsor_id : 'NL-778201';
      const rankTitle = isExisting ? (current_rank || 'Senior Member') : (entry_tier || 'Distributor');
      const newUser = {
        norland_id: nlId,
        username: name.toLowerCase().replace(/[^a-z0-9]/g, '.'),
        role: 'distributor',
        name,
        email,
        phone: phone || '',
        country: country || 'KE',
        password,
        sponsor_id: finalSponsor,
        leg: Math.random() > 0.5 ? 'LEFT' : 'RIGHT',
        rank_title: rankTitle,
        member_status: isExisting ? 'EXISTING' : 'NEW',
        existing_norland_id: isExisting ? nlId : null,
        entry_tier: entry_tier || rankTitle,
        personal_bv: Number(body.personal_bv || body.current_bv || 250),
        group_bv: Number(body.personal_bv || body.current_bv || 250),
        total_sales_usd: Number(body.current_monthly_sales || body.current_sales || 320),
        current_monthly_sales: Number(body.current_monthly_sales || body.current_sales || 0),
        projected_monthly_sales: Number(body.projected_monthly_sales || body.projected_sales || 0),
        cluster_category: (Number(body.projected_monthly_sales || body.projected_sales || 0) >= 3000 || Number(body.current_monthly_sales || body.current_sales || 0) >= 3000 || Number(body.personal_bv || body.current_bv || 0) >= 3000) ? 'High Potential' : ((Number(body.projected_monthly_sales || body.projected_sales || 0) >= 1000 || Number(body.current_monthly_sales || body.current_sales || 0) >= 1000 || Number(body.personal_bv || body.current_bv || 0) >= 1000) ? 'Middle Level' : 'Graduate'),
        consecutive_months_maintained: 1,
        masterclass_claimed: 0,
        avatar_url: './new-3.jpg',
        status: 'Active'
      };
      db.distributors.push(newUser);
      db.site_metrics.site_subscribers += 1;
      const desc = isExisting 
        ? `Existing Norland Member ${name} (${nlId} - ${rankTitle}) linked under ${finalSponsor}`
        : `New distributor ${name} (${country}) enrolled under ${finalSponsor}`;
      db.datalogs.unshift({ time_str: nowStr, event_id: 'LOG-' + Math.floor(9100 + Math.random() * 800), category: 'DOWNLINE_EVENT', actor_name: name, actor_norland_id: nlId, ip_node: country, description: desc, severity: 'SUCCESS', payload: { sponsor_id: finalSponsor, member_status: newUser.member_status } });
      const tok = 'local_tok_' + Math.random().toString(36).slice(2);
      db.sessions[tok] = nlId;
      saveLocalDb(db);
      const { password: _, ...safeUser } = newUser;
      return { ok: true, status: 200, data: { status: 'success', token: tok, user: safeUser } };
    }

    if (action === 'dashboard') {
      const nlId = db.sessions[token];
      const user = db.distributors.find(u => u.norland_id === nlId);
      if (!user) return { ok: false, status: 401, data: { status: 'error', message: 'Unauthorized' } };

      const isSuperAdmin = user.role === 'superadmin';
      const downlines = collectDownlinesLocal(db, user.norland_id);
      let teamSales = Number(user.total_sales_usd);
      const tierSummary = { high_performer: 0, middle_level: 0, entry_level: 0 };
      downlines.forEach(d => {
        teamSales += Number(d.total_sales_usd);
        const t = d.income_status?.tier || 'Entry Level';
        if (t === 'High Performer') tierSummary.high_performer++;
        else if (t === 'Middle Level') tierSummary.middle_level++;
        else tierSummary.entry_level++;
      });

      const topPerformers = [...downlines].sort((a, b) => (b.group_bv - a.group_bv) || (b.total_sales_usd - a.total_sales_usd)).slice(0, 5);
      const directLeft = downlines.find(d => d.level === 1 && d.leg === 'LEFT') || null;
      const directRight = downlines.find(d => d.level === 1 && d.leg === 'RIGHT') || null;
      const level2 = downlines.filter(d => d.level === 2).slice(0, 4);

      const { password, ...safeUser } = user;
      const seedUser = SEED_DB.distributors.find(s => s.norland_id === user.norland_id) || {};
      safeUser.income_status = gaugeIncomeTier(
        user.income_m1_usd ?? seedUser.income_m1_usd ?? 0,
        user.income_m2_usd ?? seedUser.income_m2_usd ?? 0,
        user.income_m3_usd ?? seedUser.income_m3_usd ?? 300
      );
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          mode: 'local_preview',
          is_superadmin: isSuperAdmin,
          user: safeUser,
          site_analytics: isSuperAdmin ? { ...db.site_metrics, site_subscribers: (db.distributors || []).filter(d => d.email).length, total_registered_distributors: (db.distributors || []).filter(d => (d.role || 'distributor') === 'distributor').length } : null,
          stats: {
            personal_bv: user.personal_bv,
            group_bv: user.group_bv,
            personal_sales_usd: user.total_sales_usd,
            team_sales_usd: Math.round(teamSales * 100) / 100,
            downline_count: downlines.length,
            video_count: db.videos.length
          },
          top_performers: topPerformers,
          tier_summary: tierSummary,
          downlines,
          binary_tree: { root: safeUser, left: directLeft, right: directRight, level2 },
          datalogs: isSuperAdmin ? db.datalogs : [],
          videos: db.videos,
          countries: db.countries
        }
      };
    }

    if (action === 'countries') {
      return { ok: true, status: 200, data: { status: 'success', countries: db.countries } };
    }

    if (action === 'add_country') {
      const nlId = db.sessions[token];
      const user = db.distributors.find(u => u.norland_id === nlId);
      if (!user || user.role !== 'superadmin') return { ok: false, status: 403, data: { status: 'error', message: 'Super Admin required' } };
      const code = (body.code || '').trim().toUpperCase();
      const flagCode = (body.flag_code || '').trim().toLowerCase();
      const name = (body.name || '').trim();
      const hubCity = (body.hub_city || '').trim() || (name + ' Hub');
      if (!name || !code || flagCode.length !== 2) {
        return { ok: false, status: 422, data: { status: 'error', message: 'Country name, code, and 2-letter ISO flag code are required.' } };
      }
      if (db.countries.some(c => c.code === code)) {
        return { ok: false, status: 409, data: { status: 'error', message: `Country code '${code}' already exists.` } };
      }
      db.countries.push({ id: Date.now(), code, flag_code: flagCode, name, hub_city: hubCity, share_pct: 1 });
      db.datalogs.unshift({ time_str: nowStr, event_id: 'LOG-' + Math.floor(9100 + Math.random() * 800), category: 'GATEWAY_SYNC', actor_name: user.name, actor_norland_id: user.norland_id, ip_node: 'Admin Hubs', description: `Added supported country hub: ${name} (${code}) • ${hubCity}`, severity: 'SUCCESS', payload: { code, flag_code: flagCode, hub_city: hubCity } });
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success' } };
    }

    if (action === 'embed_video') {
      if (!db.videos) db.videos = [];
      const m = (body.youtube_url || '').match(/(?:v=|\/embed\/|\.be\/)([A-Za-z0-9_-]{11})/);
      const isDirect = (body.youtube_url || '').includes('.mp4') || (body.youtube_url || '').startsWith('blob:') || (body.youtube_url || '').startsWith('/videos/');
      const ytId = isDirect ? body.youtube_url : (m ? m[1] : (body.youtube_url || '').trim().slice(0, 11));
      const newVid = {
        id: Date.now(),
        youtube_id: ytId,
        title: body.title,
        category: body.category || 'Tuesday Masterclass',
        duration: body.duration || '45:00',
        video_source: isDirect ? 'VPS_DIRECT' : 'YOUTUBE',
        poster_url: './logo.png',
        target_cluster: body.target_cluster || 'ALL',
        is_paid: body.is_paid ? 1 : 0,
        price_usd: body.is_paid ? Number(body.price_usd || 0) : 0
      };
      db.videos.unshift(newVid);
      db.datalogs.unshift({
        time_str: nowStr,
        event_id: 'LOG-' + Math.floor(9100 + Math.random() * 800),
        category: 'VIDEO_ACCESS',
        actor_name: 'Edson Prucka (Admin)',
        actor_norland_id: 'NL-778201',
        ip_node: 'Masterclass Studio',
        description: `Published YouTube masterclass "${newVid.title}"`,
        severity: 'SUCCESS',
        payload: { video_id: newVid.id, youtube_id: ytId, target_cluster: newVid.target_cluster }
      });
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', youtube_id: ytId, video: newVid } };
    }

    if (action === 'upload_video_chunk') {
      if (!db.videos) db.videos = [];
      const chunkIndex = parseInt(body.chunk_index || 0, 10);
      const totalChunks = parseInt(body.total_chunks || 1, 10);
      if (chunkIndex >= totalChunks - 1) {
        const newVid = {
          id: Date.now(),
          youtube_id: body.video_url || `/videos/${body.file_name || 'video.mp4'}`,
          title: body.title || 'Masterclass Video',
          category: body.category || 'Tuesday Masterclass',
          duration: body.duration || '45:00',
          added_by: body.added_by || 'Edson Prucka (Admin)',
          created_at: new Date().toISOString().replace('T', ' ').slice(0, 19),
          file_size_bytes: Number(body.file_size_bytes || 0),
          video_source: 'VPS_DIRECT',
          poster_url: './logo.png',
          target_cluster: body.target_cluster || 'ALL'
        };
        db.videos.unshift(newVid);
        db.datalogs.unshift({
          time_str: nowStr,
          event_id: 'LOG-' + Math.floor(9100 + Math.random() * 800),
          category: 'VPS_VIDEO_UPLOAD',
          actor_name: newVid.added_by,
          actor_norland_id: 'NL-778201',
          ip_node: 'Masterclass Studio',
          description: `Uploaded masterclass video "${newVid.title}" (${body.file_name || 'video.mp4'})`,
          severity: 'SUCCESS',
          payload: { video_id: newVid.id, video_url: newVid.youtube_id, target_cluster: newVid.target_cluster }
        });
        saveLocalDb(db);
        return { ok: true, status: 200, data: { status: 'success', video_id: newVid.id, video_url: newVid.youtube_id, message: 'Video uploaded and published successfully!' } };
      }
      return { ok: true, status: 200, data: { status: 'in_progress', chunk_index: chunkIndex, total_chunks: totalChunks } };
    }

    
    if (action === 'claim_masterclass') {
      const actorId = body.norland_id || 'NL-778201';
      const dist = db.distributors.find(d => d.norland_id === actorId);
      if (!dist) {
        return { ok: false, status: 404, data: { status: 'error', message: 'Distributor not found.' } };
      }
      dist.masterclass_claimed = 1;
      const cluster = dist.cluster_category || 'Graduate';
      const clusterVideo = (db.videos || []).find(v => v.target_cluster === cluster) || (db.videos || [])[0] || null;

      db.datalogs.unshift({
        time_str: nowStr,
        event_id: 'LOG-' + Math.floor(9200 + Math.random() * 800),
        category: 'MASTERCLASS_ENROLL',
        actor_name: dist.name,
        actor_norland_id: dist.norland_id,
        ip_node: 'Portal Dashboard',
        description: `${dist.name} claimed exclusive ${cluster} Masterclass`,
        severity: 'SUCCESS',
        payload: { cluster, masterclass_claimed: 1 }
      });

      saveLocalDb(db);
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          message: `🎉 Congratulations! You are now enrolled in the ${cluster} Leadership Masterclass.`,
          cluster: cluster,
          masterclass_claimed: 1,
          video: clusterVideo,
          unlocked_video: clusterVideo
        }
      };
    }

    if (action === 'videos') {
      if (!db.videos) db.videos = [];
      let list = db.videos;
      const reqCl = body.cluster || (typeof options !== 'undefined' ? options.cluster : '');
      if (reqCl && reqCl !== 'ALL') {
        list = db.videos.filter(v => v.target_cluster === reqCl || v.target_cluster === 'ALL' || !v.target_cluster);
      }
      return { ok: true, status: 200, data: { status: 'success', videos: list } };
    }

    if (action === 'delete_video') {
      if (!db.videos) db.videos = [];
      const vidId = body.id;
      const rawTarget = body.youtube_url || body.video_url;
      const targetVid = db.videos.find(v => v.id == vidId || (rawTarget && v.youtube_id === rawTarget));
      db.videos = db.videos.filter(v => v.id != vidId && (!rawTarget || v.youtube_id !== rawTarget));
      if (targetVid) {
        db.datalogs.unshift({
          time_str: nowStr,
          event_id: 'LOG-' + Math.floor(9100 + Math.random() * 800),
          category: 'VIDEO_DELETE',
          actor_name: 'Edson Prucka (Admin)',
          actor_norland_id: 'NL-778201',
          ip_node: 'Masterclass Studio',
          description: `Deleted masterclass video "${targetVid.title}"`,
          severity: 'WARNING',
          payload: { video_id: targetVid.id, title: targetVid.title }
        });
      }
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', message: 'Video removed from vault.' } };
    }

    if (action === 'products') {
      if (!db.products) db.products = JSON.parse(JSON.stringify(SEED_DB.products));
      const isPub = (options?.query?.public === '1' || String(body?.public || '') === '1');
      const list = isPub
        ? db.products.filter(p => !['inactive', 'disabled', 'off'].includes(String(p.status || '').trim().toLowerCase()))
        : db.products;
      return { ok: true, status: 200, data: { status: 'success', products: list } };
    }

    if (action === 'inventory_analytics') {
      if (!db.products) db.products = JSON.parse(JSON.stringify(SEED_DB.products));
      if (!db.inventory_transactions) db.inventory_transactions = JSON.parse(JSON.stringify(SEED_DB.inventory_transactions));
      
      const sorted = [...db.products].sort((a,b) => (b.units_sold||0) - (a.units_sold||0));
      const topSelling = sorted[0] || null;
      const slowMoving = [...db.products].sort((a,b) => (a.units_sold||0) - (b.units_sold||0))[0] || null;
      const lowStock = db.products.filter(p => (p.stock_quantity||0) <= (p.reorder_threshold||15));
      const totalUnits = db.products.reduce((acc, p) => acc + (p.stock_quantity||0), 0);
      const totalValuation = db.products.reduce((acc, p) => acc + ((p.stock_quantity||0) * (p.price||0)), 0);

      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          top_selling: topSelling,
          slow_moving: slowMoving,
          low_stock: lowStock,
          total_units: totalUnits,
          total_valuation: Math.round(totalValuation * 100) / 100,
          products: db.products,
          recent_transactions: db.inventory_transactions
        }
      };
    }

    if (action === 'toggle_product_price') {
      if (!db.products) db.products = JSON.parse(JSON.stringify(SEED_DB.products));
      const pid = body.product_id;
      const show = body.show_price !== undefined ? (body.show_price ? 1 : 0) : 1;
      if (body.toggle_all) {
        db.products.forEach(p => p.show_price = show);
      } else {
        const prod = db.products.find(p => p.id === pid);
        if (prod) prod.show_price = show;
      }
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', show_price: show } };
    }

    if (action === 'toggle_product_status') {
      if (!db.products) db.products = JSON.parse(JSON.stringify(SEED_DB.products));
      const pid = Number(body.product_id || 0);
      const isActive = body.is_active === undefined ? true : Boolean(Number(body.is_active));
      const newStatus = isActive ? 'In Stock' : 'Inactive';
      const prod = db.products.find(p => Number(p.id) === pid);
      if (prod) prod.status = newStatus;
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', product_id: pid, product_status: newStatus, is_active: isActive ? 1 : 0 } };
    }

    if (action === 'save_product') {
      if (!db.products) db.products = JSON.parse(JSON.stringify(SEED_DB.products));
      const id = body.id ? Number(body.id) : 0;
      if (id > 0) {
        const idx = db.products.findIndex(p => p.id === id);
        if (idx !== -1) {
          db.products[idx] = { ...db.products[idx], ...body, id };
        }
      } else {
        const newId = Date.now();
        db.products.push({ ...body, id: newId, units_sold: 0, status: 'In Stock' });
      }
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success' } };
    }

    if (action === 'apply_stock_movement') {
      if (!db.products) db.products = JSON.parse(JSON.stringify(SEED_DB.products));
      if (!db.inventory_transactions) db.inventory_transactions = JSON.parse(JSON.stringify(SEED_DB.inventory_transactions));
      const pid = Number(body.product_id);
      const qty = Number(body.quantity);
      const type = body.document_type || 'STOCK_OUT';
      const prod = db.products.find(p => p.id === pid);
      if (prod) {
        if (type === 'STOCK_IN') {
          prod.stock_quantity = (prod.stock_quantity || 0) + qty;
        } else {
          prod.stock_quantity = Math.max(0, (prod.stock_quantity || 0) - qty);
          prod.units_sold = (prod.units_sold || 0) + qty;
        }
      }
      if (body.transaction_id) {
        const tx = db.inventory_transactions.find(t => t.id === Number(body.transaction_id));
        if (tx) tx.verification_status = 'APPLIED_TO_LEDGER';
      }
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', product_id: pid } };
    }

    if (action === 'blog_posts') {
      if (!db.blog_posts) db.blog_posts = JSON.parse(JSON.stringify(SEED_DB.blog_posts));
      const includeDrafts = Boolean(options.include_drafts || body.include_drafts);
      const list = includeDrafts
        ? db.blog_posts
        : db.blog_posts.filter(p => p.is_published !== 0 && p.is_published !== false && p.status !== 'DRAFT');
      return { ok: true, status: 200, data: { status: 'success', posts: list } };
    }

    if (action === 'save_blog_post') {
      if (!db.blog_posts) db.blog_posts = JSON.parse(JSON.stringify(SEED_DB.blog_posts));
      const id = body.id ? Number(body.id) : 0;
      const isPub = (body.is_published === 0 || body.is_published === false || body.status === 'DRAFT') ? 0 : 1;
      let savedId = id;
      if (id > 0) {
        const idx = db.blog_posts.findIndex(p => p.id === id);
        if (idx !== -1) {
          db.blog_posts[idx] = { ...db.blog_posts[idx], ...body, id, is_published: isPub };
        }
      } else {
        savedId = Date.now();
        db.blog_posts.unshift({ ...body, id: savedId, is_published: isPub, date_str: body.date_str || 'Today', author: body.author || 'Edson Prucka' });
      }
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', id: savedId, post_id: savedId, is_published: isPub } };
    }

    if (action === 'delete_blog_post') {
      if (!db.blog_posts) db.blog_posts = JSON.parse(JSON.stringify(SEED_DB.blog_posts));
      db.blog_posts = db.blog_posts.filter(p => p.id !== Number(body.id));
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success' } };
    }

    if (action === 'testimonials') {
      if (!Array.isArray(db.testimonials)) db.testimonials = [];
      return { ok: true, status: 200, data: { status: 'success', testimonials: db.testimonials } };
    }

    if (action === 'save_testimonial') {
      if (!Array.isArray(db.testimonials)) db.testimonials = [];
      const personName = String(body.person_name || '').trim();
      const story = String(body.story || '').trim();
      if (!personName || !story) {
        return { ok: false, status: 400, data: { status: 'error', message: 'Person name and story are required.' } };
      }
      const words = story.split(/\s+/).filter(Boolean).length;
      if (words > 500) {
        return { ok: false, status: 400, data: { status: 'error', message: `Story exceeds 500 words (${words} words).` } };
      }
      const item = {
        id: Date.now(),
        person_name: personName,
        person_role: String(body.person_role || '').trim(),
        image_url: String(body.image_base64 || body.image_url || './hero-main.png'),
        story,
        product_code: String(body.product_code || '').trim(),
        product_name: String(body.product_name || '').trim(),
        created_at: new Date().toISOString()
      };
      db.testimonials.unshift(item);
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', id: item.id, image_url: item.image_url, message: 'Testimonial published successfully.' } };
    }

    if (action === 'delete_testimonial') {
      if (!Array.isArray(db.testimonials)) db.testimonials = [];
      db.testimonials = db.testimonials.filter(t => Number(t.id) !== Number(body.id));
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', message: 'Testimonial removed.' } };
    }

    if (action === 'hall_of_excellence') {
      if (!Array.isArray(db.hall_of_excellence)) db.hall_of_excellence = [];
      return { ok: true, status: 200, data: { status: 'success', awardees: db.hall_of_excellence } };
    }

    if (action === 'save_hall_awardee') {
      if (!Array.isArray(db.hall_of_excellence)) db.hall_of_excellence = [];
      const name = String(body.awardee_name || '').trim();
      const award = String(body.award_title || '').trim();
      const quarter = String(body.quarter_label || '').trim();
      if (!name || !award || !quarter) {
        return { ok: false, status: 400, data: { status: 'error', message: 'Awardee name, excellence award, and quarter are required.' } };
      }
      const item = {
        id: Date.now(),
        awardee_name: name,
        award_title: award,
        quarter_label: quarter,
        chapter: String(body.chapter || '').trim(),
        image_url: String(body.image_base64 || body.image_url || './hero-main.png'),
        is_current: body.is_current === 0 || body.is_current === false ? 0 : 1,
        created_at: new Date().toISOString()
      };
      db.hall_of_excellence.unshift(item);
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', id: item.id, image_url: item.image_url, message: `${name} added to Hall of Excellence.` } };
    }

    if (action === 'toggle_hall_awardee_status') {
      if (!Array.isArray(db.hall_of_excellence)) db.hall_of_excellence = [];
      const row = db.hall_of_excellence.find(a => Number(a.id) === Number(body.id));
      if (row) row.is_current = body.is_current ? 1 : 0;
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', message: row && row.is_current ? 'Moved to Current Quarter Honorees.' : 'Archived to Previous Awardees.' } };
    }

    if (action === 'archive_hall_quarter') {
      if (!Array.isArray(db.hall_of_excellence)) db.hall_of_excellence = [];
      db.hall_of_excellence.forEach(a => { a.is_current = 0; });
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', message: 'All current quarter awardees moved to Previous Awardees archive.' } };
    }

    if (action === 'delete_hall_awardee') {
      if (!Array.isArray(db.hall_of_excellence)) db.hall_of_excellence = [];
      db.hall_of_excellence = db.hall_of_excellence.filter(a => Number(a.id) !== Number(body.id));
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', message: 'Awardee removed.' } };
    }

    if (action === 'book_virtual_consultation') {
      if (!Array.isArray(db.medical_appointments)) db.medical_appointments = [];
      const aptCode = 'APT-' + Math.random().toString(36).slice(2, 8).toUpperCase();
      db.medical_appointments.unshift({
        id: Date.now(),
        appointment_code: aptCode,
        patient_name: body.patient_name || '',
        patient_phone: body.patient_phone || '',
        patient_email: body.patient_email || '',
        scheduled_at: body.scheduled_at || '',
        reason: body.reason || 'Free Virtual Wellness Consultation',
        visit_type: 'VIRTUAL',
        payment_status: 'FREE',
        consultation_fee_usd: 0,
        status: 'SCHEDULED'
      });
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', appointment_code: aptCode, message: `Free virtual consultation (${aptCode}) scheduled.` } };
    }

    if (action === 'gallery') {
      if (!db.gallery) db.gallery = JSON.parse(JSON.stringify(SEED_DB.gallery));
      const cat = (body.cat || options.cat || 'all').toLowerCase();
      const items = (cat === 'all') ? db.gallery : db.gallery.filter(g => (g.cat || '').toLowerCase() === cat);
      return { ok: true, status: 200, data: { status: 'success', gallery: items } };
    }

    if (action === 'add_gallery_item') {
      if (!db.gallery) db.gallery = JSON.parse(JSON.stringify(SEED_DB.gallery));
      const img = body.img_url || body.img || '';
      const title = body.title || 'Untitled Highlight';
      const cat = (body.cat || 'awards').toLowerCase();
      const label = body.label || (cat === 'awards' ? 'Awards & Trophies' : (cat === 'keynotes' ? 'Keynotes' : (cat === 'studio' ? 'Studio Portraits' : 'Highlights')));
      if (!img) return { ok: false, status: 422, data: { status: 'error', message: 'Image is required' } };
      const newItem = { id: Date.now(), img_url: img, title, cat, label };
      db.gallery.unshift(newItem);
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', item: newItem } };
    }

    if (action === 'delete_gallery_item') {
      if (!db.gallery) db.gallery = JSON.parse(JSON.stringify(SEED_DB.gallery));
      const targetId = Number(body.id);
      const targetImg = body.img || body.img_url;
      db.gallery = db.gallery.filter(g => {
        if (targetId && g.id === targetId) return false;
        if (targetImg && g.img_url === targetImg) return false;
        return true;
      });
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success' } };
    }

    if (action === 'payment_config') {
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          currency: 'USD',
          paystack_public_key: 'pk_test_sample_usd_norwell',
          paystack_currency: 'USD',
          iotech_client_id: 'iotech_client_norwell_usd',
          iotech_api_base: 'https://pay.iotec.io/api',
          iotech_currency: 'USD',
          google_client_id: '812345678901-norland-google-oauth.apps.googleusercontent.com'
        }
      };
    }

    if (action === 'initiate_payment') {
      if (!db.payments) db.payments = JSON.parse(JSON.stringify(SEED_DB.payments || []));
      const gateway = (body.gateway || 'paystack').toLowerCase();
      const method = (body.payment_method || 'card').toLowerCase();
      const itemType = (body.item_type || 'product').toLowerCase();
      const amount = Number(body.amount_usd || body.amount || 0);
      const email = body.customer_email || 'client@norland.com';
      const name = body.customer_name || 'Valued Customer';
      const phone = body.customer_phone || '';
      const prodCode = body.product_code || 'NL-ORDER';
      const prodName = body.product_name || 'Norland Formulation Pack';
      const qty = Number(body.quantity || 1);
      const cartItems = Array.isArray(body.cart_items) ? body.cart_items : [];

      if (amount <= 0) {
        return { ok: false, status: 422, data: { status: 'error', message: 'Amount in USD must be greater than zero.' } };
      }

      if (itemType === 'product' && Array.isArray(db.products)) {
        const itemsToCheck = cartItems.length > 0 ? cartItems : [{ code: prodCode, quantity: qty }];
        for (const ci of itemsToCheck) {
          const storeProd = db.products.find(p => p.code === ci.code);
          if (storeProd) {
            const avail = Number(storeProd.stock_quantity || 0);
            const reqQty = Number(ci.quantity || 1);
            if (avail <= 0) {
              return { ok: false, status: 422, data: { status: 'error', message: `Sorry, ${storeProd.name} is currently out of stock.` } };
            }
            if (avail < reqQty) {
              return { ok: false, status: 422, data: { status: 'error', message: `Only ${avail} unit(s) of ${storeProd.name} available in store stock.` } };
            }
          }
        }
      }

      const refPrefix = gateway === 'paystack' ? 'PAY-PS' : (method === 'mobile_money' ? 'PAY-IOTEC-MOMO' : 'PAY-IOTEC-CARD');
      const reference = `${refPrefix}-${Date.now()}-${Math.floor(1000 + Math.random() * 9000)}`;

      const newPayment = {
        id: Date.now(),
        reference,
        gateway,
        payment_method: method,
        item_type: itemType,
        amount_usd: Math.round(amount * 100) / 100,
        currency: 'USD',
        customer_name: name,
        customer_email: email,
        customer_phone: phone,
        product_code: prodCode,
        product_name: prodName,
        quantity: qty,
        cart_items: cartItems,
        status: 'PENDING',
        created_at: new Date().toISOString().replace('T', ' ').slice(0, 19)
      };

      db.payments.unshift(newPayment);

      db.datalogs.unshift({
        time_str: nowStr,
        event_id: 'LOG-' + Math.floor(9300 + Math.random() * 700),
        category: 'PAYMENT_INITIATE',
        actor_name: name,
        actor_norland_id: 'STOREFRONT',
        ip_node: gateway.toUpperCase() + ' USD Gateway',
        description: `Initiated $${amount.toFixed(2)} USD checkout via ${gateway.toUpperCase()} (${method}) for ${prodName}`,
        severity: 'INFO',
        payload: { reference, gateway, method, amount_usd: amount }
      });

      saveLocalDb(db);

      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          reference,
          gateway,
          payment_method: method,
          amount_usd: amount,
          currency: 'USD',
          paystack_public_key: 'pk_test_sample_usd_norwell',
          iotech_client_id: 'iotech_client_norwell_usd',
          checkout_url: gateway === 'paystack' 
            ? `https://checkout.paystack.com/${reference}` 
            : `https://pay.iotec.io/checkout/${reference}`,
          message: `Payment initiated successfully via ${gateway.toUpperCase()} in USD.`
        }
      };
    }

    if (action === 'verify_payment') {
      if (!db.payments) db.payments = JSON.parse(JSON.stringify(SEED_DB.payments || []));
      const ref = body.reference;
      if (!ref) {
        return { ok: false, status: 422, data: { status: 'error', message: 'Transaction reference is required.' } };
      }

      let payment = db.payments.find(p => p.reference === ref);
      if (!payment) {
        payment = {
          id: Date.now(),
          reference: ref,
          gateway: body.gateway || 'paystack',
          payment_method: body.payment_method || 'card',
          amount_usd: Number(body.amount_usd || 45.00),
          currency: 'USD',
          customer_name: body.customer_name || 'Customer',
          customer_email: body.customer_email || 'client@norland.com',
          customer_phone: body.customer_phone || '',
          product_code: body.product_code || 'NL-GI01',
          product_name: body.product_name || 'Norland Formulation Pack',
          quantity: Number(body.quantity || 1),
          status: 'COMPLETED',
          created_at: new Date().toISOString().replace('T', ' ').slice(0, 19)
        };
        db.payments.unshift(payment);
      } else {
        payment.status = 'COMPLETED';
        payment.completed_at = new Date().toISOString().replace('T', ' ').slice(0, 19);
      }
      if ((payment.item_type || 'product') === 'event_ticket' && !payment.ticket_code) {
        payment.ticket_code = `TKT-2026-${Math.floor(100000 + Math.random() * 900000)}`;
      }
      if ((payment.item_type || 'product') === 'product' && Array.isArray(db.products)) {
        const itemsToDeduct = Array.isArray(payment.cart_items) && payment.cart_items.length > 0
          ? payment.cart_items
          : (payment.product_code ? [{ code: payment.product_code, quantity: Number(payment.quantity || 1) }] : []);
        for (const ci of itemsToDeduct) {
          const prod = db.products.find(p => p.code === ci.code);
          if (prod) {
            const qtyBought = Math.max(1, Number(ci.quantity || 1));
            prod.stock_quantity = Math.max(0, Number(prod.stock_quantity || 0) - qtyBought);
            prod.units_sold = Number(prod.units_sold || 0) + qtyBought;
            const reorder = Number(prod.reorder_threshold || 15);
            prod.status = prod.stock_quantity <= 0 ? 'Out of Stock' : (prod.stock_quantity <= reorder ? 'Low Stock' : 'In Stock');
          }
        }
      }

      db.datalogs.unshift({
        time_str: nowStr,
        event_id: 'LOG-' + Math.floor(9400 + Math.random() * 600),
        category: 'PAYMENT_SETTLED',
        actor_name: payment.customer_name,
        actor_norland_id: 'SETTLEMENT',
        ip_node: payment.gateway.toUpperCase() + ' Webhook/Instant',
        description: `Settled $${payment.amount_usd.toFixed(2)} USD payment (${payment.reference}) via ${payment.gateway.toUpperCase()}`,
        severity: 'SUCCESS',
        payload: { reference: ref, amount_usd: payment.amount_usd, status: 'COMPLETED' }
      });

      saveLocalDb(db);

      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          verified: true,
          reference: ref,
          amount_usd: payment.amount_usd,
          currency: 'USD',
          payment,
          message: 'USD Payment successfully verified and settled.'
        }
      };
    }

    if (action === 'events') {
      if (!db.events) db.events = JSON.parse(JSON.stringify(SEED_DB.events || []));
      return { ok: true, status: 200, data: { status: 'success', events: db.events.filter(e => Number(e.is_active) !== 0) } };
    }

    if (action === 'save_event') {
      if (!db.events) db.events = JSON.parse(JSON.stringify(SEED_DB.events || []));
      const id = Number(body.id || 0);
      const evt = {
        id: id || Date.now(),
        code: (body.code || `EVT-${Date.now().toString().slice(-4)}`).toUpperCase(),
        title: body.title || 'Norland Event',
        event_date: body.event_date || 'TBD',
        venue: body.venue || 'Nairobi',
        description: body.description || '',
        general_price_usd: Number(body.general_price_usd || 25),
        vip_price_usd: Number(body.vip_price_usd || 75),
        image_url: body.image_url || './pruckasss.jpg',
        is_active: 1
      };
      if (id) {
        const idx = db.events.findIndex(e => e.id === id);
        if (idx >= 0) db.events[idx] = evt;
        else db.events.unshift(evt);
      } else {
        db.events.unshift(evt);
      }
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', id: evt.id, code: evt.code } };
    }

    if (action === 'delete_event') {
      if (!db.events) db.events = [];
      db.events = db.events.filter(e => e.id !== Number(body.id));
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success' } };
    }

    if (action === 'upload_product_image') {
      const url = body.image_data || './new-2.jpg';
      return { ok: true, status: 200, data: { status: 'success', url, public_url: url } };
    }

    if (action === 'manual_stock_movement') {
      if (!db.products) db.products = JSON.parse(JSON.stringify(SEED_DB.products || []));
      if (!db.inventory_transactions) db.inventory_transactions = [];
      const prod = db.products.find(p => Number(p.id) === Number(body.product_id));
      if (!prod) return { ok: false, status: 404, data: { status: 'error', message: 'Product not found.' } };
      const txType = (body.transaction_type || 'STOCK_IN').toUpperCase();
      const qty = Math.max(1, Number(body.quantity || 1));
      const curStock = Number(prod.stock_quantity || 0);
      if (txType === 'STOCK_OUT' && curStock < qty) {
        return { ok: false, status: 422, data: { status: 'error', message: `Cannot stock out ${qty} units; only ${curStock} in store.` } };
      }
      const newStock = txType === 'STOCK_IN' ? curStock + qty : Math.max(0, curStock - qty);
      prod.stock_quantity = newStock;
      if (txType === 'STOCK_OUT') prod.units_sold = Number(prod.units_sold || 0) + qty;
      const docRef = body.document_ref || `RCPT-${Date.now().toString().slice(-6)}`;
      const tx = {
        id: Date.now(),
        transaction_type: txType,
        product_id: prod.id,
        product_code: prod.code,
        product_name: prod.name,
        quantity: qty,
        document_ref: docRef,
        declared_qty: qty,
        ocr_detected_qty: qty,
        verification_status: 'APPLIED_TO_LEDGER',
        verified_by: 'Warehouse Operator',
        created_at: new Date().toISOString().replace('T', ' ').slice(0, 19)
      };
      db.inventory_transactions.unshift(tx);
      saveLocalDb(db);
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          receipt: { ...tx, previous_stock: curStock, new_stock: newStock, note: body.note || 'Physical warehouse count verified' }
        }
      };
    }

    if (action === 'event_bookings') {
      if (!db.payments) db.payments = JSON.parse(JSON.stringify(SEED_DB.payments || []));
      const bookings = db.payments.filter(p => p.item_type === 'event_ticket');
      return { ok: true, status: 200, data: { status: 'success', bookings } };
    }

    if (action === 'schedule_order') {
      if (!db.payments) db.payments = [];
      const p = db.payments.find(x => x.reference === body.reference);
      if (p) {
        p.delivery_status = (body.delivery_status || 'SCHEDULED').toUpperCase();
        p.scheduled_delivery_date = body.scheduled_delivery_date || '';
        saveLocalDb(db);
      }
      return { ok: true, status: 200, data: { status: 'success' } };
    }

    if (action === 'staff_users') {
      const staff = (db.distributors || []).filter(u => ['superadmin', 'admin', 'manager', 'receptionist', 'inventory_manager', 'event_manager', 'order_scheduler', 'doctor'].includes(String(u.role || '').toLowerCase()));
      return { ok: true, status: 200, data: { status: 'success', staff } };
    }

    if (action === 'save_staff_user') {
      if (!db.distributors) db.distributors = [];
      const id = Number(body.id || 0);
      const permsJson = JSON.stringify(body.permissions || []);
      if (id > 0) {
        const u = db.distributors.find(x => x.id === id);
        if (u) {
          u.name = body.name; u.email = body.email; u.phone = body.phone || '';
          u.username = body.username || u.username; u.role = body.role; u.permissions_json = permsJson;
          if (body.password) u.password = body.password;
        }
      } else {
        db.distributors.unshift({
          id: Date.now(),
          norland_id: 'NL-STF-' + Math.floor(1000 + Math.random() * 8999),
          username: body.username || body.email.split('@')[0],
          role: body.role || 'inventory_manager',
          name: body.name,
          email: body.email,
          phone: body.phone || '',
          password: body.password || 'Staff@2026!',
          permissions_json: permsJson,
          status: 'Active'
        });
      }
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success' } };
    }

    if (action === 'delete_staff_user' || action === 'delete_user') {
      db.distributors = (db.distributors || []).filter(u => u.id !== Number(body.id) || u.norland_id === 'NL-778201');
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success' } };
    }

    if (action === 'toggle_user_status') {
      const u = (db.distributors || []).find(x => x.id === Number(body.id));
      if (!u) return { ok: false, status: 404, data: { status: 'error', message: 'User not found.' } };
      if (u.norland_id === 'NL-778201') return { ok: false, status: 422, data: { status: 'error', message: 'Primary Super Admin cannot be suspended.' } };
      u.status = body.status || (String(u.status).toLowerCase() === 'suspended' ? 'Active' : 'Suspended');
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', id: u.id, new_status: u.status } };
    }

    if (action === 'payments') {
      if (!db.payments) db.payments = JSON.parse(JSON.stringify(SEED_DB.payments || []));
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          payments: db.payments,
          total_usd: db.payments.filter(p => p.status === 'COMPLETED').reduce((acc, p) => acc + (Number(p.amount_usd) || 0), 0)
        }
      };
    }

    if (action === 'change_user_role') {
      const u = (db.distributors || []).find(x => Number(x.id) === Number(body.id));
      if (!u) return { ok: false, status: 404, data: { status: 'error', message: 'User not found.' } };
      if (u.norland_id === 'NL-778201' && body.role !== 'superadmin') {
        return { ok: false, status: 422, data: { status: 'error', message: 'Primary Super Admin role cannot be changed.' } };
      }
      u.role = String(body.role || u.role || 'distributor').toLowerCase();
      if (Array.isArray(body.permissions)) u.permissions_json = JSON.stringify(body.permissions);
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', id: u.id, role: u.role } };
    }

    if (action === 'clinic_overview') {
      if (!db.medical_appointments) db.medical_appointments = [];
      if (!db.medical_consultations) db.medical_consultations = [];
      if (!db.medical_prescriptions) db.medical_prescriptions = [];
      const payList = (db.payments || []).filter(p => p.item_type === 'consultation');
      const revUsd = payList.filter(p => p.status === 'COMPLETED').reduce((a, p) => a + (Number(p.amount_usd) || 0), 0);
      const pendUsd = payList.filter(p => p.status === 'PENDING').reduce((a, p) => a + (Number(p.amount_usd) || 0), 0);
      const doctors = (db.distributors || []).filter(u => ['doctor', 'superadmin', 'manager'].includes(String(u.role || '').toLowerCase()));
      const rxs = db.medical_prescriptions.map(rx => {
        const pr = (db.products || []).find(p => Number(p.id) === Number(rx.product_id));
        return { ...rx, current_stock: pr ? pr.stock_quantity : 0, unit_price: pr ? pr.price : 0 };
      });
      const dispRxs = rxs.filter(r => r.status === 'DISPENSED');
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          revenue: {
            consultation_revenue_usd: Number(revUsd.toFixed(2)),
            pending_consultation_usd: Number(pendUsd.toFixed(2)),
            paid_consultations_count: payList.filter(p => p.status === 'COMPLETED').length,
            appointments_total: db.medical_appointments.length,
            pending_prescriptions_count: rxs.filter(r => r.status === 'PENDING_DISPENSE').length,
            dispensed_prescriptions_count: dispRxs.length,
            dispensed_units_total: dispRxs.reduce((a, r) => a + (Number(r.quantity) || 0), 0),
            dispensed_value_usd: Number(dispRxs.reduce((a, r) => a + (Number(r.quantity) || 0) * (Number(r.unit_price) || 0), 0).toFixed(2))
          },
          doctors,
          appointments: db.medical_appointments,
          consultations: db.medical_consultations,
          prescriptions: rxs,
          consultation_payments: payList
        }
      };
    }

    if (action === 'schedule_appointment') {
      if (!db.medical_appointments) db.medical_appointments = [];
      const patientName = String(body.patient_name || '').trim();
      const scheduledAt = String(body.scheduled_at || '').trim();
      if (!patientName || !scheduledAt) {
        return { ok: false, status: 422, data: { status: 'error', message: 'Patient name and appointment date/time are required.' } };
      }
      const doc = (db.distributors || []).find(u => Number(u.id) === Number(body.doctor_id));
      const aptCode = 'APT-' + new Date().getFullYear() + '-' + Math.random().toString(16).slice(2, 8).toUpperCase();
      const fee = body.visit_type === 'VIRTUAL' ? 0 : Math.max(0, Number(body.consultation_fee_usd || 20));
      const isVirtual = body.visit_type === 'VIRTUAL';
      const payStatus = isVirtual ? 'FREE' : String(body.payment_status || 'PENDING').toUpperCase();
      if (payStatus === 'PAID' && fee > 0) {
        if (!db.payments) db.payments = [];
        db.payments.unshift({
          id: db.payments.length + 1,
          reference: 'CON-DESK-' + Math.random().toString(16).slice(2, 10).toUpperCase(),
          gateway: 'clinic_desk',
          payment_method: 'desk',
          item_type: 'consultation',
          amount_usd: fee,
          currency: 'USD',
          customer_name: patientName,
          customer_email: body.patient_email || 'clinic-patient@norland.com',
          customer_phone: body.patient_phone || '',
          product_code: 'CONSULT-01',
          product_name: `Medical Consultation (${aptCode})`,
          quantity: 1,
          status: 'COMPLETED',
          created_at: new Date().toISOString().slice(0, 19).replace('T', ' ')
        });
      }
      const apt = {
        id: db.medical_appointments.length + 1,
        appointment_code: aptCode,
        patient_name: patientName,
        patient_phone: body.patient_phone || '',
        patient_email: body.patient_email || '',
        doctor_id: doc ? doc.id : null,
        doctor_name: doc ? doc.name : 'On-Duty Doctor',
        scheduled_at: scheduledAt,
        reason: body.reason || 'General Medical Consultation',
        consultation_fee_usd: fee,
        payment_status: payStatus,
        visit_type: isVirtual ? 'VIRTUAL' : 'IN_PERSON',
        meeting_link: isVirtual ? (body.meeting_link || '') : '',
        status: 'SCHEDULED'
      };
      db.medical_appointments.unshift(apt);
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', id: apt.id, appointment_code: aptCode } };
    }

    if (action === 'update_appointment_status') {
      const apt = (db.medical_appointments || []).find(a => Number(a.id) === Number(body.id));
      if (!apt) return { ok: false, status: 404, data: { status: 'error', message: 'Appointment not found.' } };
      apt.status = String(body.status || apt.status).toUpperCase();
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', id: apt.id, new_status: apt.status } };
    }

    if (action === 'submit_consultation') {
      if (!db.medical_consultations) db.medical_consultations = [];
      if (!db.medical_prescriptions) db.medical_prescriptions = [];
      const apt = (db.medical_appointments || []).find(a => Number(a.id) === Number(body.appointment_id));
      if (!apt || !String(body.diagnosis || '').trim()) {
        return { ok: false, status: 422, data: { status: 'error', message: 'Appointment and diagnosis are required.' } };
      }
      const sessionUser = (db.sessions && token && db.sessions[token]) || { name: 'Clinic Doctor', id: 1 };
      const consult = {
        id: db.medical_consultations.length + 1,
        appointment_id: apt.id,
        patient_name: apt.patient_name,
        patient_phone: apt.patient_phone || '',
        doctor_id: sessionUser.id || 1,
        doctor_name: sessionUser.name || 'Clinic Doctor',
        symptoms: body.symptoms || '',
        diagnosis: body.diagnosis || '',
        clinical_notes: body.clinical_notes || '',
        created_at: new Date().toISOString().slice(0, 19).replace('T', ' ')
      };
      db.medical_consultations.unshift(consult);
      const meds = Array.isArray(body.medications) ? body.medications : [];
      meds.forEach(m => {
        const pr = (db.products || []).find(p => Number(p.id) === Number(m.product_id));
        if (!pr) return;
        db.medical_prescriptions.unshift({
          id: db.medical_prescriptions.length + 1,
          consultation_id: consult.id,
          appointment_id: apt.id,
          patient_name: apt.patient_name,
          doctor_name: consult.doctor_name,
          product_id: pr.id,
          product_code: pr.code,
          product_name: pr.name,
          quantity: Math.max(1, Number(m.quantity || 1)),
          dosage_instructions: m.dosage_instructions || 'As directed',
          status: 'PENDING_DISPENSE'
        });
      });
      apt.status = 'COMPLETED';
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', consultation_id: consult.id } };
    }

    if (action === 'dispense_prescription') {
      const rx = (db.medical_prescriptions || []).find(r => Number(r.id) === Number(body.prescription_id));
      if (!rx) return { ok: false, status: 404, data: { status: 'error', message: 'Prescription not found.' } };
      if (rx.status !== 'PENDING_DISPENSE') return { ok: false, status: 409, data: { status: 'error', message: 'Already dispensed.' } };
      const pr = (db.products || []).find(p => Number(p.id) === Number(rx.product_id));
      if (!pr || Number(pr.stock_quantity) < Number(rx.quantity)) {
        return { ok: false, status: 422, data: { status: 'error', message: 'Insufficient stock to dispense.' } };
      }
      pr.stock_quantity = Number(pr.stock_quantity) - Number(rx.quantity);
      pr.units_sold = Number(pr.units_sold || 0) + Number(rx.quantity);
      rx.status = 'DISPENSED';
      rx.dispensed_by = 'Manager';
      rx.dispense_explanation = body.dispense_explanation || '';
      rx.dispensed_at = new Date().toISOString().slice(0, 19).replace('T', ' ');
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', prescription_id: rx.id, new_stock: pr.stock_quantity } };
    }

    if (action === 'pos_summary') {
      const rows = (db.payments || []).filter(p => ['pos_cash', 'pos_iotec_momo', 'pos_ewallet_variance'].includes(p.item_type) && p.status === 'COMPLETED');
      let cashUsd = 0, ewalletUsd = 0, ewalletUnits = 0, cashCnt = 0, ewCnt = 0;
      rows.forEach(r => {
        if (r.item_type === 'pos_ewallet_variance') {
          ewCnt++;
          ewalletUsd += Number(r.ewallet_stock_value_usd || 0);
          ewalletUnits += Number(r.quantity || 0);
        } else {
          cashCnt++;
          cashUsd += Number(r.amount_usd || 0);
        }
      });
      const openBos = (db._backorders || []).filter(b => b.status === 'OPEN').map(b => {
        const pr = (db.products || []).find(p => Number(p.id) === Number(b.product_id));
        return { ...b, current_shelf_stock: pr ? Number(pr.stock_quantity || 0) : 0 };
      });
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          summary: {
            cash_sales_usd: Number(cashUsd.toFixed(2)),
            cash_sales_count: cashCnt,
            ewallet_variance_usd: Number(ewalletUsd.toFixed(2)),
            ewallet_pickups_count: ewCnt,
            ewallet_units_picked_up: ewalletUnits,
            open_backorders_count: openBos.length,
            open_backorders_units: openBos.reduce((s, b) => s + Number(b.qty_pending || 0), 0)
          },
          open_backorders: openBos,
          recent_pos_sales: rows
        }
      };
    }

    if (action === 'pos_checkout') {
      const clientType = String(body.client_type || 'CASH').toUpperCase();
      const allowBo = body.allow_backorder !== false;
      const items = Array.isArray(body.items) ? body.items : [];
      if (!items.length) return { ok: false, status: 422, data: { status: 'error', message: 'Add at least one product to POS.' } };
      if (clientType === 'NORLAND_EWALLET' && !String(body.customer_norland_id || '').trim()) {
        return { ok: false, status: 422, data: { status: 'error', message: 'Norland Member ID is required for E-Wallet pickup.' } };
      }
      if (clientType === 'IOTEC_MOMO' && !String(body.customer_phone || '').trim()) {
        return { ok: false, status: 422, data: { status: 'error', message: 'Client Mobile Money phone is required for ioTec prompt.' } };
      }
      if (clientType === 'IOTEC_MOMO') {
        let calcUsd = 0, calcUnits = 0;
        const names = [];
        for (const it of items) {
          const pr = (db.products || []).find(p => Number(p.id) === Number(it.product_id));
          const q = Math.max(1, Number(it.quantity || 1));
          if (!pr || (!allowBo && Number(pr.stock_quantity) < q)) {
            return { ok: false, status: 422, data: { status: 'error', message: `Insufficient stock for ${pr ? pr.name : 'item'}.` } };
          }
          calcUsd += Number(pr.price || 0) * q;
          calcUnits += q;
          names.push(`${q}x ${pr.name}`);
        }
        const ref = 'POS-IOTEC-' + Math.random().toString(16).slice(2, 10).toUpperCase();
        const ugxAmt = Math.round(calcUsd * activeFxRate);
        if (!db.payments) db.payments = [];
        db.payments.unshift({
          id: db.payments.length + 1,
          reference: ref,
          gateway: 'iotech',
          payment_method: 'mobile_money',
          item_type: 'pos_iotec_momo',
          amount_usd: Number(calcUsd.toFixed(2)),
          customer_name: body.customer_name || 'Walk-in Client',
          customer_phone: body.customer_phone || '',
          product_name: names.join(', '),
          quantity: calcUnits,
          status: 'PENDING',
          _pos_items: items,
          _allow_bo: allowBo,
          notes: body.notes || '',
          created_at: new Date().toISOString().slice(0, 19).replace('T', ' ')
        });
        saveLocalDb(db);
        return { ok: true, status: 200, data: { status: 'pending_iotec', reference: ref, amount_usd: Number(calcUsd.toFixed(2)), amount_ugx: ugxAmt, phone: body.customer_phone, is_demo: true, message: `Mobile Money prompt for UGX ${ugxAmt.toLocaleString()} sent to ${body.customer_phone}.` } };
      }

      let totalVal = 0, totalUnits = 0, boUnits = 0;
      const names = [];
      if (!db._backorders) db._backorders = [];
      const isEw = clientType === 'NORLAND_EWALLET';
      const ref = (isEw ? 'POS-EWALLET-' : 'POS-CASH-') + Math.random().toString(16).slice(2, 10).toUpperCase();

      for (const it of items) {
        const pr = (db.products || []).find(p => Number(p.id) === Number(it.product_id));
        const qty = Math.max(1, Number(it.quantity || 1));
        if (!pr || (!allowBo && Number(pr.stock_quantity) < qty)) {
          return { ok: false, status: 422, data: { status: 'error', message: `Insufficient stock for ${pr ? pr.name : 'item'}.` } };
        }
        const cur = Math.max(0, Number(pr.stock_quantity || 0));
        const nowQ = Math.min(cur, qty);
        const boQ = Math.max(0, qty - nowQ);
        pr.stock_quantity = cur - nowQ;
        pr.units_sold = Number(pr.units_sold || 0) + nowQ;
        if (boQ > 0) {
          boUnits += boQ;
          pr.pending_backorders = Number(pr.pending_backorders || 0) + boQ;
          db._backorders.unshift({
            id: db._backorders.length + 1,
            reference: 'BO-' + Math.random().toString(16).slice(2, 8).toUpperCase(),
            payment_reference: ref,
            customer_name: body.customer_name || 'Walk-in Client',
            customer_phone: body.customer_phone || '',
            product_id: pr.id,
            product_code: pr.code,
            product_name: pr.name,
            qty_ordered: qty,
            qty_fulfilled: nowQ,
            qty_pending: boQ,
            client_type: clientType,
            status: 'OPEN',
            created_at: new Date().toISOString().slice(0, 19).replace('T', ' ')
          });
        }
        totalVal += Number(pr.price || 0) * qty;
        totalUnits += qty;
        names.push(boQ > 0 ? `${qty}x ${pr.name} (${nowQ} now, ${boQ} BO)` : `${qty}x ${pr.name}`);
      }
      if (!db.payments) db.payments = [];
      db.payments.unshift({
        id: db.payments.length + 1,
        reference: ref,
        gateway: isEw ? 'norland_ewallet' : 'pos_cash',
        payment_method: isEw ? 'ewallet_pickup' : 'cash',
        item_type: isEw ? 'pos_ewallet_variance' : 'pos_cash',
        amount_usd: isEw ? 0 : Number(totalVal.toFixed(2)),
        ewallet_stock_value_usd: isEw ? Number(totalVal.toFixed(2)) : 0,
        customer_name: body.customer_name || 'Walk-in Client',
        customer_phone: body.customer_phone || '',
        customer_norland_id: body.customer_norland_id || '',
        product_name: names.join(', '),
        quantity: totalUnits,
        cash_denominations: body.cash_denominations || null,
        cash_tendered_ugx: Number(body.cash_tendered_ugx || 0),
        change_due_ugx: Number(body.change_due_ugx || 0),
        backordered_units: boUnits,
        status: 'COMPLETED',
        notes: body.notes || '',
        created_at: new Date().toISOString().slice(0, 19).replace('T', ' ')
      });
      saveLocalDb(db);
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          reference: ref,
          client_type: clientType,
          total_units: totalUnits,
          backordered_units: boUnits,
          total_stock_value_usd: Number(totalVal.toFixed(2)),
          cash_collected_usd: isEw ? 0 : Number(totalVal.toFixed(2)),
          ewallet_variance_usd: isEw ? Number(totalVal.toFixed(2)) : 0
        }
      };
    }

    if (action === 'pos_verify_iotec') {
      const pay = (db.payments || []).find(p => p.reference === body.reference);
      if (!pay) return { ok: false, status: 404, data: { status: 'error', message: 'Reference not found.' } };
      if (!body.manual_confirm && pay.status !== 'COMPLETED') {
        return { ok: true, status: 200, data: { status: 'success', payment_state: 'PENDING', is_demo: true } };
      }
      if (pay.status !== 'COMPLETED') {
        let boUnits = 0;
        if (!db._backorders) db._backorders = [];
        for (const it of (pay._pos_items || [])) {
          const pr = (db.products || []).find(p => Number(p.id) === Number(it.product_id));
          if (!pr) continue;
          const qty = Math.max(1, Number(it.quantity || 1));
          const cur = Math.max(0, Number(pr.stock_quantity || 0));
          const nowQ = Math.min(cur, qty);
          const boQ = Math.max(0, qty - nowQ);
          pr.stock_quantity = cur - nowQ;
          pr.units_sold = Number(pr.units_sold || 0) + nowQ;
          if (boQ > 0) {
            boUnits += boQ;
            db._backorders.unshift({ id: db._backorders.length + 1, reference: 'BO-' + Math.random().toString(16).slice(2, 8).toUpperCase(), payment_reference: pay.reference, customer_name: pay.customer_name, customer_phone: pay.customer_phone, product_id: pr.id, product_code: pr.code, product_name: pr.name, qty_ordered: qty, qty_fulfilled: nowQ, qty_pending: boQ, client_type: 'IOTEC_MOMO', status: 'OPEN', created_at: new Date().toISOString().slice(0, 19).replace('T', ' ') });
          }
        }
        pay.status = 'COMPLETED';
        pay.backordered_units = boUnits;
        saveLocalDb(db);
      }
      return { ok: true, status: 200, data: { status: 'success', payment_state: 'COMPLETED', reference: pay.reference, backordered_units: pay.backordered_units || 0 } };
    }

    if (action === 'fulfill_backorder') {
      const bo = (db._backorders || []).find(b => Number(b.id) === Number(body.backorder_id));
      if (!bo) return { ok: false, status: 404, data: { status: 'error', message: 'Backorder not found.' } };
      const pr = (db.products || []).find(p => Number(p.id) === Number(bo.product_id));
      const cur = pr ? Math.max(0, Number(pr.stock_quantity || 0)) : 0;
      if (cur <= 0) return { ok: false, status: 422, data: { status: 'error', message: '0 on shelf — restock first.' } };
      const rel = Math.min(cur, Number(bo.qty_pending || 0), Number(body.quantity || bo.qty_pending));
      pr.stock_quantity = cur - rel;
      pr.units_sold = Number(pr.units_sold || 0) + rel;
      bo.qty_fulfilled = Number(bo.qty_fulfilled || 0) + rel;
      bo.qty_pending = Math.max(0, Number(bo.qty_pending || 0) - rel);
      if (bo.qty_pending === 0) bo.status = 'FULFILLED';
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', fulfilled_qty: rel, remaining_pending: bo.qty_pending, message: `Released ${rel}x ${bo.product_name}!` } };
    }

    if (action === 'payment_status') {
      const ref = String(options.query?.reference || body.reference || '');
      const pay = (db.payments || []).find(p => p.reference === ref);
      if (!pay) return { ok: false, status: 404, data: { status: 'error', message: 'Payment not found.' } };
      return { ok: true, status: 200, data: { status: 'success', payment: { ...pay, amount_ugx: Math.round((Number(pay.amount_usd) || 0) * activeFxRate), fx_rate: activeFxRate } } };
    }

    if (action === 'sandbox_confirm_payment') {
      const ref = String(body.reference || '');
      const pay = (db.payments || []).find(p => p.reference === ref);
      if (!pay) return { ok: false, status: 404, data: { status: 'error', message: 'Payment not found.' } };
      if (String(body.decision || '').toLowerCase() === 'decline') {
        pay.status = 'FAILED';
        saveLocalDb(db);
        return { ok: false, status: 400, data: { status: 'error', declined: true, message: 'Payment was declined by customer.' } };
      }
      pay.sandbox_approved = true;
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', approved: true, reference: ref } };
    }

    if (action === 'daily_briefing') {
      const sessionUser = (db.sessions && token && db.sessions[token]) || { name: 'Edson Prucka', role: 'superadmin' };
      const totalUnits = (db.products || []).reduce((s, p) => s + (Number(p.stock_quantity) || 0), 0);
      const lowStock = (db.products || []).filter(p => Number(p.stock_quantity) <= Number(p.reorder_threshold || 15)).length;
      const pendingRx = (db.medical_prescriptions || []).filter(r => r.status === 'PENDING_DISPENSE').length;
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          today: new Date().toISOString().slice(0, 10),
          yesterday: new Date(Date.now() - 86400000).toISOString().slice(0, 10),
          staff_name: sessionUser.name || 'Staff',
          role: sessionUser.role || 'superadmin',
          insights: {
            yesterday_signups: 0,
            today_signups: 0,
            yesterday_sales_usd: 0,
            yesterday_orders_count: 0,
            yesterday_consultations: 0,
            yesterday_stock_in: 0,
            yesterday_stock_out: 0,
            current_total_units: totalUnits,
            low_stock_count: lowStock,
            pending_rx_count: pendingRx,
            active_appointments: (db.medical_appointments || []).length
          },
          verifications: db._daily_verifications || { morning: null, evening: null }
        }
      };
    }

    if (action === 'verify_stock_session') {
      const sessionType = String(body.session_type || 'MORNING').toUpperCase();
      const totalUnits = (db.products || []).reduce((s, p) => s + (Number(p.stock_quantity) || 0), 0);
      if (!db._daily_verifications) db._daily_verifications = { morning: null, evening: null };
      db._daily_verifications[sessionType === 'MORNING' ? 'morning' : 'evening'] = {
        verified_by: 'Manager',
        created_at: new Date().toISOString().slice(0, 19).replace('T', ' ')
      };
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', session_type: sessionType, total_units: totalUnits } };
    }

    if (action === 'batch_stock_in') {
      const items = Array.isArray(body.items) ? body.items : [];
      if (!items.length) return { ok: false, status: 422, data: { status: 'error', message: 'Add at least one incoming product.' } };
      const processed = [];
      let totalUnits = 0;
      for (const it of items) {
        const pr = (db.products || []).find(p => Number(p.id) === Number(it.product_id));
        const qty = Math.max(1, Number(it.quantity || 1));
        if (!pr) continue;
        const prev = Number(pr.stock_quantity || 0);
        pr.stock_quantity = prev + qty;
        pr.stock_added = Number(pr.stock_added || 0) + qty;
        totalUnits += qty;
        processed.push({ id: pr.id, code: pr.code, name: pr.name, previous_stock: prev, quantity: qty, new_stock: pr.stock_quantity });
      }
      saveLocalDb(db);
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          invoice_number: body.invoice_number || body.date_brought || new Date().toISOString().slice(0, 10),
          date_brought: body.date_brought || new Date().toISOString().slice(0, 10),
          supplier_name: body.supplier_name || 'External Supplier',
          received_by: 'Manager',
          total_units: totalUnits,
          items: processed
        }
      };
    }

    if (action === 'fx_rate' || action === 'refresh_fx_rate') {
      const savedRate = Number(db.manual_fx_rate || 3700);
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          base: 'USD',
          target: 'UGX',
          rate: savedRate > 100 ? savedRate : 3700,
          date: new Date().toISOString().slice(0, 10),
          fetched_at: new Date().toISOString().slice(0, 19).replace('T', ' '),
          source: db.manual_fx_rate ? 'manual_admin' : 'local_fallback'
        }
      };
    }

    if (action === 'set_fx_rate') {
      const r = Math.round(Number(body.rate || 0) * 100) / 100;
      if (!r || r <= 100 || r > 100000) {
        return { ok: false, status: 400, data: { status: 'error', message: 'Please enter a valid UGX per 1 USD rate.' } };
      }
      db.manual_fx_rate = r;
      saveLocalDb(db);
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          base: 'USD',
          target: 'UGX',
          rate: r,
          date: new Date().toISOString().slice(0, 10),
          source: 'manual_admin',
          message: `Exchange rate updated to 1 USD = ${r} UGX.`
        }
      };
    }

    if (action === 'registered_emails') {
      const rows = (db.distributors || []).filter(d => d.email).map(d => ({
        id: d.id || 0,
        norland_id: d.norland_id,
        name: d.name,
        email: d.email,
        role: d.role || 'distributor',
        country: d.country || 'KE',
        cluster_category: d.cluster_category || 'Graduate',
        status: d.status || 'Active',
        created_at: d.created_at || ''
      }));
      const sa = (db.distributors || []).find(d => d.role === 'superadmin' || d.norland_id === 'NL-778201');
      return {
        ok: true,
        status: 200,
        data: {
          status: 'success',
          emails: rows,
          superadmin_email: db._superadmin_report_email || sa?.email || 'edson@norland.com',
          last_eat_report_date: db._last_eat_report_date || 'Not sent yet',
          last_eat_report_status: db._last_eat_report_status || 'Scheduled for 07:00 EAT daily',
          eat_now: new Date(Date.now() + 3 * 3600000).toISOString().replace('T', ' ').slice(0, 19) + ' EAT',
          resend_configured: false
        }
      };
    }

    if (action === 'update_superadmin_email') {
      const em = String(body.email || '').trim();
      if (!em || !em.includes('@')) return { ok: false, status: 422, data: { status: 'error', message: 'Valid email required.' } };
      const sa = (db.distributors || []).find(d => d.role === 'superadmin' || d.norland_id === 'NL-778201');
      if (sa) sa.email = em;
      db._superadmin_report_email = em;
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', email: em, message: `Super Admin & daily report email updated to ${em}.` } };
    }

    if (action === 'send_email_campaign') {
      const targets = (db.distributors || []).filter(d => d.email);
      db.datalogs.unshift({
        time_str: nowStr,
        event_id: 'LOG-' + Math.floor(9100 + Math.random() * 800),
        category: 'EMAIL_CAMPAIGN',
        actor_name: 'Super Admin',
        actor_norland_id: 'NL-778201',
        ip_node: 'Resend Desk',
        description: `Simulated '${body.campaign_type || 'announcement'}' campaign "${body.subject}" (${targets.length} recipients)`,
        severity: 'INFO',
        payload: body
      });
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', total_targeted: targets.length, sent_count: targets.length, failed_count: 0, message: `Campaign queued for ${targets.length} registered emails (live Resend sends via PHP).` } };
    }

    if (action === 'run_daily_eat_report') {
      const todayEat = new Date(Date.now() + 3 * 3600000).toISOString().slice(0, 10);
      db._last_eat_report_date = todayEat;
      db._last_eat_report_status = `Preview triggered at ${todayEat} EAT`;
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'sent', recipient: db._superadmin_report_email || 'edson@norland.com', eat_now: todayEat + ' EAT' } };
    }

    if (action === 'shift_checkin') {
      const stamp = new Date().toISOString().replace('T', ' ').slice(0, 19) + ' EAT';
      db.datalogs.unshift({
        time_str: nowStr,
        event_id: 'LOG-' + Math.floor(9100 + Math.random() * 800),
        category: 'SHIFT_CHECKIN',
        actor_name: 'Staff Member',
        actor_norland_id: 'NL-STAFF',
        ip_node: 'Operations Desk',
        description: `Checked in & started shift at ${stamp}`,
        severity: 'SUCCESS',
        payload: { checked_in_at: stamp }
      });
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', checked_in_at: stamp } };
    }

    if (action === 'collect_clinic_fee') {
      const apt = (db.medical_appointments || []).find(a => Number(a.id) === Number(body.id));
      if (apt) {
        apt.payment_status = 'PAID';
        apt.consultation_fee_usd = Math.round((Number(body.fee_ugx || 250000) / 4350) * 100) / 100;
        apt.status = 'CHECKED_IN';
        saveLocalDb(db);
      }
      return { ok: true, status: 200, data: { status: 'success', fee_ugx: Number(body.fee_ugx || 250000), new_status: 'CHECKED_IN' } };
    }

    if (action === 'shift_checkout') {
      const stamp = new Date().toISOString().replace('T', ' ').slice(0, 19) + ' EAT';
      db.datalogs.unshift({
        time_str: nowStr,
        event_id: 'LOG-' + Math.floor(9100 + Math.random() * 800),
        category: 'SHIFT_CHECKOUT',
        actor_name: 'Staff Member',
        actor_norland_id: 'NL-STAFF',
        ip_node: 'Operations Desk',
        description: `Ended shift at ${stamp}`,
        severity: 'INFO',
        payload: { checked_out_at: stamp }
      });
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', shift: { checked_out_at: stamp, duration_minutes: 480 }, message: 'Shift ended.' } };
    }

    if (action === 'payroll_dashboard') {
      const staff = (db.distributors || []).filter(d => (d.role || 'distributor') !== 'distributor');
      const advs = db._salary_advances || [];
      const outAdv = advs.filter(a => ['ACTIVE', 'PARTIAL'].includes(a.status)).reduce((s, a) => s + Number(a.balance_remaining || 0), 0);
      const runs = db._payroll_runs || [];
      const reqRunId = Number(options?.query?.run_id || 0) || Number(runs[0]?.id || 0);
      const items = (db._payroll_items || []).filter(it => !reqRunId || Number(it.run_id) === reqRunId);
      return { ok: true, status: 200, data: { status: 'success', country_code: 'UG', currency_code: 'UGX', staff_members: staff, profiles: db._payroll_profiles || [], adjustments: db._payroll_adjustments || [], runs, active_run_id: reqRunId, run_items: items, shifts: db._staff_shifts || [], advances: advs, outstanding_advances_total: outAdv } };
    }

    if (action === 'save_payroll_adjustment') {
      if (!db._payroll_adjustments) db._payroll_adjustments = [];
      const period = body.period_label || new Date().toISOString().slice(0, 7);
      const rec = {
        norland_id: body.norland_id,
        staff_name: body.staff_name || body.norland_id,
        period_label: period,
        commissions: Math.max(0, Number(body.commissions || 0)),
        absenteeism: Math.max(0, Number(body.absenteeism || 0)),
        attendance_irregularities: Math.max(0, Number(body.attendance_irregularities || 0)),
        early_checkout: Math.max(0, Number(body.early_checkout || 0)),
        lateness: Math.max(0, Number(body.lateness || 0)),
        task_penalties: Math.max(0, Number(body.task_penalties || 0)),
        other_post_tax: Math.max(0, Number(body.other_post_tax || 0)),
        notes: body.notes || ''
      };
      const idx = db._payroll_adjustments.findIndex(a => a.norland_id === rec.norland_id && a.period_label === rec.period_label);
      if (idx >= 0) db._payroll_adjustments[idx] = rec; else db._payroll_adjustments.unshift(rec);
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', message: `Monthly commissions & adjustments saved for ${rec.staff_name} (${period}).` } };
    }

    if (action === 'record_salary_advance') {
      if (!db._salary_advances) db._salary_advances = [];
      const amt = Number(body.amount_advanced || 0);
      const mos = Math.max(1, Number(body.repayment_months || 1));
      const ref = 'ADV-' + Math.random().toString(16).slice(2, 8).toUpperCase();
      db._salary_advances.unshift({
        id: db._salary_advances.length + 1,
        reference: ref,
        norland_id: body.norland_id,
        staff_name: body.staff_name || body.norland_id,
        role: 'staff',
        currency_code: 'UGX',
        amount_advanced: amt,
        repayment_months: mos,
        monthly_installment: Math.round((amt / mos) * 100) / 100,
        amount_recovered: 0,
        balance_remaining: amt,
        start_period: body.start_period || new Date().toISOString().slice(0, 7),
        disbursement_method: body.disbursement_method || 'Cash',
        reason: body.reason || '',
        status: 'ACTIVE',
        created_at: new Date().toISOString().slice(0, 19).replace('T', ' ')
      });
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', reference: ref, message: `Salary Advance ${ref} (UGX ${amt.toLocaleString()}) recorded.` } };
    }

    if (action === 'cancel_salary_advance') {
      const adv = (db._salary_advances || []).find(a => Number(a.id) === Number(body.id));
      if (adv && Number(adv.amount_recovered || 0) === 0) {
        adv.status = 'CANCELLED';
        adv.balance_remaining = 0;
        saveLocalDb(db);
      }
      return { ok: true, status: 200, data: { status: 'success', message: 'Advance cancelled.' } };
    }

    if (action === 'save_payroll_profile') {
      if (!db._payroll_profiles) db._payroll_profiles = [];
      const idx = db._payroll_profiles.findIndex(p => p.norland_id === body.norland_id);
      const prof = {
        norland_id: body.norland_id,
        staff_name: body.staff_name || body.norland_id,
        role: body.role || 'staff',
        country_code: 'UG',
        currency_code: 'UGX',
        base_salary: Number(body.base_salary || 0),
        taxable_allowances: Number(body.taxable_allowances || 0),
        non_taxable_allowances: Number(body.non_taxable_allowances || 0),
        apply_paye: body.apply_paye !== undefined ? (body.apply_paye ? 1 : 0) : 1,
        apply_nssf: body.apply_nssf !== undefined ? (body.apply_nssf ? 1 : 0) : 1,
        apply_lst: body.apply_lst ? 1 : 0,
        bank_name: body.bank_name || '',
        bank_account: body.bank_account || ''
      };
      if (idx >= 0) db._payroll_profiles[idx] = prof; else db._payroll_profiles.push(prof);
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', message: `Uganda (UGX) payroll profile saved for ${prof.staff_name}.` } };
    }

    if (action === 'generate_payroll_run') {
      const profs = db._payroll_profiles || [];
      if (!profs.length) return { ok: false, status: 422, data: { status: 'error', message: 'Add at least one payroll profile first.' } };
      const runId = Date.now();
      const period = body.period_label || new Date().toISOString().slice(0, 7);
      const calcUgLst = (inc) => inc <= 100000 ? 0 : inc <= 200000 ? 1250 : inc <= 300000 ? 2500 : inc <= 400000 ? 5000 : inc <= 500000 ? 7500 : inc <= 600000 ? 10000 : inc <= 750000 ? 15000 : inc <= 1000000 ? 18750 : 25000;
      const calcUgPaye = (taxInc) => {
        if (taxInc <= 235000) return 0;
        if (taxInc <= 335000) return Math.round((taxInc - 235000) * 0.10 * 100) / 100;
        if (taxInc <= 410000) return Math.round((10000 + (taxInc - 335000) * 0.20) * 100) / 100;
        let t = 25000 + (taxInc - 410000) * 0.30;
        if (taxInc > 10000000) t += (taxInc - 10000000) * 0.10;
        return Math.round(t * 100) / 100;
      };

      const items = profs.map(p => {
        const adj = (db._payroll_adjustments || []).find(a => a.norland_id === p.norland_id && a.period_label === period) || {};
        const mem = (db.distributors || []).find(d => d.norland_id === p.norland_id) || {};
        const base = Number(p.base_salary || 0);
        const taxAl = Number(p.taxable_allowances || 0);
        const nonTaxAl = Number(p.non_taxable_allowances || 0);
        const comm = Number(body.default_bonus || 0) + Number(adj.commissions || 0);
        const gross = base + taxAl + nonTaxAl + comm;
        const abs = Number(adj.absenteeism || 0);
        const irr = Number(adj.attendance_irregularities || 0);
        const ear = Number(adj.early_checkout || 0);
        const lat = Number(adj.lateness || 0);
        const pen = Number(adj.task_penalties || 0);
        const totAdj = -(abs + irr + ear + lat + pen);
        const chargeableWages = Math.max(0, base + taxAl + comm + totAdj);
        const lst = Number(p.apply_lst) ? calcUgLst(chargeableWages) : 0;
        const taxableIncome = Math.max(0, chargeableWages - lst);
        const paye = Number(p.apply_paye ?? 1) ? calcUgPaye(taxableIncome) : 0;
        const nssf = Number(p.apply_nssf ?? 1) ? Math.round(chargeableWages * 0.05 * 100) / 100 : 0;
        const otherPost = Number(body.default_deduction || 0) + Number(adj.other_post_tax || 0);
        let availNet = Math.max(0, gross + totAdj - lst - paye - nssf - otherPost);
        let advDed = 0;
        (db._salary_advances || []).forEach(a => {
          if (a.norland_id === p.norland_id && ['ACTIVE', 'PARTIAL'].includes(a.status) && a.balance_remaining > 0 && a.start_period <= period && a.last_deducted_period !== period && availNet > 0) {
            const take = Math.min(availNet, a.balance_remaining, a.monthly_installment);
            a.amount_recovered = Number(a.amount_recovered || 0) + take;
            a.balance_remaining = Math.max(0, Number(a.balance_remaining) - take);
            a.last_deducted_period = period;
            a.status = a.balance_remaining <= 0 ? 'RECOVERED' : 'PARTIAL';
            advDed += take;
            availNet -= take;
          }
        });
        const details = {
          phone: mem.phone || p.bank_account || '256700000000',
          date_registered: mem.created_at || 'Jan 13, 2026',
          taxable_allowances: taxAl,
          non_taxable_allowances: nonTaxAl,
          commissions: comm,
          absenteeism: abs,
          attendance_irregularities: irr,
          early_checkout: ear,
          lateness: lat,
          task_penalties: pen,
          total_earnings_adjustments: totAdj,
          lst_deduction: lst,
          taxable_income: taxableIncome,
          other_post_tax: otherPost
        };
        return {
          run_id: runId, norland_id: p.norland_id, staff_name: p.staff_name, role: p.role,
          base_salary: base, taxable_allowances: taxAl, non_taxable_allowances: nonTaxAl,
          allowances: taxAl + nonTaxAl, bonuses: comm, earnings_adjustments: totAdj,
          taxable_income: taxableIncome, gross_pay: gross, nssf_employee: nssf,
          lst_deduction: lst, paye_tax: paye, other_deductions: otherPost,
          advance_deduction: advDed, net_pay: availNet, shift_hours: 160, attendance_days: 22,
          details_json: JSON.stringify(details), status: 'APPROVED'
        };
      });
      const totNet = items.reduce((s, x) => s + x.net_pay, 0);
      const runCode = 'PR-' + period.replace('-', '');
      db._payroll_runs = [{ id: runId, run_code: runCode, period_label: period, country_code: 'UG', currency_code: 'UGX', total_gross: items.reduce((s, x) => s + x.gross_pay, 0), total_paye: items.reduce((s, x) => s + x.paye_tax, 0), total_nssf: items.reduce((s, x) => s + x.nssf_employee, 0), total_net: totNet, status: 'FINALIZED' }, ...(db._payroll_runs || [])];
      db._payroll_items = [...items, ...(db._payroll_items || [])];
      saveLocalDb(db);
      return { ok: true, status: 200, data: { status: 'success', run_id: runId, run_code: runCode, total_net: totNet, currency: 'UGX' } };
    }

    if (action === 'verify_staff_otp') {
      const sa = (db.distributors || []).find(u => u.norland_id === 'NL-778201') || db.distributors[0];
      if (!sa) return { ok: false, status: 404, data: { status: 'error', message: 'Staff account not found.' } };
      const tok = 'local_tok_' + Math.random().toString(36).slice(2);
      db.sessions[tok] = sa.norland_id;
      saveLocalDb(db);
      const { password, ...safeUser } = sa;
      return { ok: true, status: 200, data: { status: 'success', token: tok, user: safeUser, redirect: './admin.html' } };
    }

    if (action === 'resend_staff_otp') {
      return { ok: true, status: 200, data: { status: 'otp_required', otp_required: true, otp_token: body.otp_token || 'local_otp', message: 'OTP resent (use live PHP server for Resend email delivery).' } };
    }

    return { ok: false, status: 404, data: { status: 'error', message: 'Unknown action' } };
  }

  async function apiCall(action, options = {}) {
    const method = options.method || 'GET';
    const body = options.body || {};
    const token = options.token || localStorage.getItem('norland_token') || '';
    const cluster = options.cluster || body.cluster || '';

    // Try live PHP server first if on http/https
    if (window.location.protocol.startsWith('http')) {
      try {
        const headers = { 'Content-Type': 'application/json' };
        if (token) headers['Authorization'] = `Bearer ${token}`;
        let url = `${API_BASE}?action=${encodeURIComponent(action)}`;
        if (cluster) url += `&cluster=${encodeURIComponent(cluster)}`;
        if (options.query && typeof options.query === 'object') {
          Object.entries(options.query).forEach(([qk, qv]) => {
            if (qv !== undefined && qv !== null) url += `&${encodeURIComponent(qk)}=${encodeURIComponent(String(qv))}`;
          });
        }
        const res = await fetch(url, {
          method,
          headers,
          body: method === 'POST' ? JSON.stringify(body) : undefined
        });
        const text = await res.text();
        if (text && text.trim().startsWith('{')) {
          const parsed = JSON.parse(text);
          return { ok: res.ok, status: res.status, data: parsed };
        }
      } catch {
        // Fall through to built-in localStorage engine if Apache is stopped
      }
    }

    return localApi(action, method, body, token, options);
  }

  const CURRENCY_KEY = 'norwell_currency';
  const FX_CACHE_KEY = 'norwell_fx_cache';
  let activeFxRate = 4350;
  let activeFxDate = '';

  try {
    const cachedFx = JSON.parse(localStorage.getItem(FX_CACHE_KEY) || '{}');
    if (cachedFx && Number(cachedFx.rate) > 100) {
      activeFxRate = Number(cachedFx.rate);
      activeFxDate = String(cachedFx.date || '');
    }
  } catch {}

  const NorwellCurrency = {
    get() {
      const c = (localStorage.getItem(CURRENCY_KEY) || 'UGX').toUpperCase();
      return c === 'USD' ? 'USD' : 'UGX';
    },
    set(cur) {
      const next = String(cur || 'USD').toUpperCase() === 'UGX' ? 'UGX' : 'USD';
      localStorage.setItem(CURRENCY_KEY, next);
      window.dispatchEvent(new CustomEvent('norland:currency', { detail: { currency: next, rate: activeFxRate } }));
      return next;
    },
    getRate() {
      return activeFxRate;
    },
    getFxRate() {
      return activeFxRate;
    },
    setRate(rate) {
      const r = Number(rate || 0);
      if (r > 100) {
        activeFxRate = r;
        activeFxDate = new Date().toISOString().slice(0, 10);
        try {
          localStorage.setItem(FX_CACHE_KEY, JSON.stringify({ rate: activeFxRate, date: activeFxDate, source: 'manual_admin' }));
        } catch {}
        window.dispatchEvent(new CustomEvent('norland:currency', { detail: { currency: this.get(), rate: activeFxRate } }));
      }
      return activeFxRate;
    },
    getMeta() {
      return { rate: activeFxRate, date: activeFxDate };
    },
    async sync(force = false) {
      const today = new Date().toISOString().slice(0, 10);
      if (!force && activeFxDate === today && activeFxRate > 100) {
        return { rate: activeFxRate, date: activeFxDate };
      }
      const res = await apiCall(force ? 'refresh_fx_rate' : 'fx_rate', { method: force ? 'POST' : 'GET' });
      if (res.ok && res.data && Number(res.data.rate) > 100) {
        activeFxRate = Number(res.data.rate);
        activeFxDate = String(res.data.date || today);
        try {
          localStorage.setItem(FX_CACHE_KEY, JSON.stringify({ rate: activeFxRate, date: activeFxDate, source: res.data.source || 'live' }));
        } catch {}
        window.dispatchEvent(new CustomEvent('norland:currency', { detail: { currency: this.get(), rate: activeFxRate } }));
      }
      return { rate: activeFxRate, date: activeFxDate };
    },
    format(usdAmount, curOverride) {
      const cur = curOverride ? (String(curOverride).toUpperCase() === 'UGX' ? 'UGX' : 'USD') : this.get();
      const usd = Number(usdAmount || 0);
      if (cur === 'UGX') {
        const ugx = Math.round(usd * activeFxRate);
        return `UGX ${ugx.toLocaleString('en-US')}`;
      }
      return `$${usd.toFixed(2)}`;
    }
  };

  const NorwellVideoStore = (() => {
    const DB_NAME = 'norwell_media_db';
    const STORE_NAME = 'videos';
    const urlCache = new Map();

    function openDb() {
      return new Promise((resolve, reject) => {
        if (!('indexedDB' in global)) {
          reject(new Error('IndexedDB unavailable'));
          return;
        }
        const req = global.indexedDB.open(DB_NAME, 1);
        req.onupgradeneeded = () => {
          const db = req.result;
          if (!db.objectStoreNames.contains(STORE_NAME)) {
            db.createObjectStore(STORE_NAME);
          }
        };
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error || new Error('Failed to open media DB'));
      });
    }

    async function save(key, blob) {
      const db = await openDb();
      return new Promise((resolve, reject) => {
        const tx = db.transaction(STORE_NAME, 'readwrite');
        tx.objectStore(STORE_NAME).put(blob, key);
        tx.oncomplete = () => resolve(`idb://${key}`);
        tx.onerror = () => reject(tx.error || new Error('Failed to save video blob'));
      });
    }

    async function get(key) {
      const db = await openDb();
      return new Promise((resolve, reject) => {
        const tx = db.transaction(STORE_NAME, 'readonly');
        const req = tx.objectStore(STORE_NAME).get(key);
        req.onsuccess = () => resolve(req.result || null);
        req.onerror = () => reject(req.error || new Error('Failed to read video blob'));
      });
    }

    async function remove(url) {
      if (!url || !String(url).startsWith('idb://')) return;
      const key = String(url).slice('idb://'.length);
      if (urlCache.has(key)) {
        try { URL.revokeObjectURL(urlCache.get(key)); } catch {}
        urlCache.delete(key);
      }
      try {
        const db = await openDb();
        await new Promise((resolve) => {
          const tx = db.transaction(STORE_NAME, 'readwrite');
          tx.objectStore(STORE_NAME).delete(key);
          tx.oncomplete = () => resolve();
          tx.onerror = () => resolve();
        });
      } catch {}
    }

    async function resolve(url) {
      if (!url || !String(url).startsWith('idb://')) return url;
      const key = String(url).slice('idb://'.length);
      if (urlCache.has(key)) return urlCache.get(key);
      const blob = await get(key);
      if (!blob) return '';
      const objectUrl = URL.createObjectURL(blob);
      urlCache.set(key, objectUrl);
      return objectUrl;
    }

    async function hydrateElements(root = document) {
      const els = root.querySelectorAll('video[data-idb-src]');
      for (const el of els) {
        const idbUrl = el.getAttribute('data-idb-src');
        if (!idbUrl) continue;
        const resolved = await resolve(idbUrl);
        if (resolved) {
          el.src = resolved;
        }
      }
    }

    return { save, get, remove, resolve, hydrateElements };
  })();

  global.NorwellApi = { call: apiCall };
  global.NorwellCurrency = NorwellCurrency;
  global.NorwellVideoStore = NorwellVideoStore;
})(window);
