/**
 * Gallery Frontend JavaScript
 * Handles gallery lightbox initialization
 */
import GLightbox from 'glightbox';
import 'glightbox/dist/css/glightbox.min.css';

class GalleryManager {
    constructor() {
        this.init();
    }

    init() {
        // Initialize GLightbox when DOM is ready
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', () => this.initLightbox());
        } else {
            this.initLightbox();
        }
    }

    /**
     * Initialize GLightbox for image galleries
     */
    initLightbox() {
        GLightbox({
            touchNavigation: true,
            loop: true,
            autoplayVideos: false,
            closeButton: true,
            zoomable: true,
            draggable: true
        });
    }
}

// Initialize gallery manager
const galleryManager = new GalleryManager();

// Export for potential external use
export default GalleryManager;